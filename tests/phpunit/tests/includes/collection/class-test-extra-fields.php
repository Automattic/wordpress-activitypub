<?php
/**
 * Test file for Extra Fields.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Collection;

use Activitypub\Collection\Actors;
use Activitypub\Collection\Extra_Fields;

/**
 * Test class for Extra Fields.
 *
 * @coversDefaultClass \Activitypub\Collection\Extra_Fields
 */
class Test_Extra_Fields extends \WP_UnitTestCase {

	/**
	 * Test the get_attachment.
	 *
	 * @covers ::fields_to_attachments
	 */
	public function test_get_attachment() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_type'    => Extra_Fields::BLOG_POST_TYPE,
				'post_content' => 'https://wordpress.org/plugins/activitypub/',
				'post_title'   => 'ActivityPub',
			)
		);

		// Multiple calls should not result in multiple "me" values in rel attribute.
		Extra_Fields::fields_to_attachments( array( $post ) );
		Extra_Fields::fields_to_attachments( array( $post ) );
		$attachments = Extra_Fields::fields_to_attachments( array( $post ) );
		$value_count = array_count_values( $attachments[1]['rel'] );

		$this->assertEquals( 1, $value_count['me'] );
	}

	/**
	 * Test that field names are decoded to plain text and values stay HTML that shows the same text.
	 *
	 * @covers ::fields_to_attachments
	 */
	public function test_html_entities_decoded() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_type'    => Extra_Fields::BLOG_POST_TYPE,
				'post_content' => 'Test content with &quot;quotes&quot; and &amp; ampersands',
				'post_title'   => 'Void&#8217;s Profile',
			)
		);

		$attachments = Extra_Fields::fields_to_attachments( array( $post ) );

		$this->assertEquals( 'PropertyValue', $attachments[0]['type'] );
		// The name is plain text: WordPress converts the HTML entity &#8217; to the UTF-8 right single quotation mark character.
		$expected_name = "Void\u{2019}s Profile";
		$this->assertEquals( $expected_name, $attachments[0]['name'] );

		// The value is HTML, so it keeps its entities and shows the same text.
		$shown = \html_entity_decode( $attachments[0]['value'], \ENT_QUOTES, 'UTF-8' );
		// wptexturize() curls the quotes when the stored content holds them literally, which WordPress 7.2's wp_kses() does.
		$this->assertMatchesRegularExpression( '/["\x{201C}]quotes["\x{201D}]/u', $shown );
		$this->assertStringContainsString( '& ampersands', $shown );
	}

	/**
	 * Test that text which looks like HTML stays text in field values.
	 *
	 * @covers ::fields_to_attachments
	 */
	public function test_text_that_looks_like_html_stays_text() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_type'    => Extra_Fields::BLOG_POST_TYPE,
				'post_content' => '&lt;iframe title=&quot;x&quot;&gt;&lt;/iframe&gt; and <a href="https://example.com/">a link</a>',
				'post_title'   => 'Website',
			)
		);

		$attachments = Extra_Fields::fields_to_attachments( array( $post ) );

		foreach ( $attachments as $attachment ) {
			$html = $attachment['value'] ?? $attachment['content'] ?? '';
			if ( '' === $html ) {
				continue;
			}

			$this->assertStringNotContainsString( '<iframe', $html, 'Text that looks like a tag is not turned into one.' );
			$this->assertStringContainsString( '<a href="https://example.com/"', $html, 'Real links are kept.' );
		}
	}

	/**
	 * The default fields include the "Powered by" entry.
	 *
	 * It used to be seeded separately by `Migration::add_default_extra_field()`, which ran before
	 * the post types were registered and recorded no flag, so it duplicated on a replayed
	 * migration and reappeared after deletion. Seeding it here instead means it inherits the
	 * empty-list check, the flag, and the timing that everything else already had.
	 *
	 * @covers ::default_actor_extra_fields
	 */
	public function test_default_fields_include_powered_by() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		$fields = Extra_Fields::default_actor_extra_fields( array(), $user_id );
		$titles = \wp_list_pluck( $fields, 'post_title' );

		$this->assertContains( 'Powered by', $titles );
	}

	/**
	 * The blog actor gets it too, as it did when migration seeded it.
	 *
	 * @covers ::default_actor_extra_fields
	 */
	public function test_blog_default_fields_include_powered_by() {
		$fields = Extra_Fields::default_actor_extra_fields( array(), Actors::BLOG_USER_ID );
		$titles = \wp_list_pluck( $fields, 'post_title' );

		// Seeding the blog actor records a site option, which would otherwise outlive this test.
		\delete_option( 'activitypub_default_extra_fields' );

		$this->assertContains( 'Powered by', $titles );
	}

	/**
	 * The "Powered by" default keeps the plain text the migration used to write.
	 *
	 * Every other default is a bare URL the loop linkifies. This one is not a URL, and its value
	 * has to stay byte-identical to what `Migration::add_default_extra_field()` produced, so no
	 * site sees its profile change.
	 *
	 * @covers ::default_actor_extra_fields
	 */
	public function test_powered_by_keeps_the_plain_text_it_always_had() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		$fields  = Extra_Fields::default_actor_extra_fields( array(), $user_id );
		$content = '';

		foreach ( $fields as $field ) {
			if ( 'Powered by' === $field->post_title ) {
				$content = $field->post_content;
			}
		}

		$this->assertStringContainsString( 'WordPress', $content );
		$this->assertStringNotContainsString( '<a ', $content, 'It was never a link, and must not become one.' );
	}

	/**
	 * Only fields anyone can read are part of the profile; the screens that manage them get all.
	 *
	 * @covers ::get_actor_fields
	 */
	public function test_get_actor_fields_returns_only_public_fields() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\wp_set_current_user( $user_id );

		$ids = array();
		foreach ( array( 'publish', 'draft', 'pending', 'private', 'future', 'password' ) as $state ) {
			$ids[ $state ] = self::factory()->post->create(
				array(
					'post_type'     => Extra_Fields::USER_POST_TYPE,
					'post_author'   => $user_id,
					'post_status'   => 'password' === $state ? 'publish' : $state,
					'post_password' => 'password' === $state ? 'secret' : '',
					'post_title'    => $state,
					'post_date'     => 'future' === $state ? \gmdate( 'Y-m-d H:i:s', \time() + DAY_IN_SECONDS ) : \current_time( 'mysql' ),
				)
			);
		}

		$public = \wp_list_pluck( Extra_Fields::get_actor_fields( $user_id ), 'ID' );

		// The screens that manage the fields are in the admin, where a query without a status finds them all.
		\set_current_screen( 'profile' );
		$all = \wp_list_pluck( Extra_Fields::get_actor_fields( $user_id, true ), 'ID' );
		\set_current_screen( 'front' );

		$this->assertSame( array( $ids['publish'] ), $public );
		$this->assertEqualsCanonicalizing( \array_values( $ids ), $all );
	}
}
