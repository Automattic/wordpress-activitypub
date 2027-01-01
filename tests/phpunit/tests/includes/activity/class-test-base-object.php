<?php
/**
 * Test file for Base_Object.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Activity;

use Activitypub\Activity\Base_Object;

/**
 * Test class for Base_Object.
 *
 * @coversDefaultClass \Activitypub\Activity\Base_Object
 */
class Test_Base_Object extends \WP_UnitTestCase {

	/**
	 * Test the to_string method.
	 *
	 * @covers ::to_string
	 */
	public function test_to_string() {
		$base_object = new Base_Object();
		$base_object->set_id( 'https://example.com/test' );

		$this->assertEquals( 'https://example.com/test', $base_object->to_string() );
	}

	/**
	 * Test the magic add method.
	 *
	 * @covers ::__call
	 *
	 * @dataProvider data_magic_add
	 *
	 * @param array $value    The value to add.
	 * @param array $expected The expected value.
	 */
	public function test_magic_add( $value, $expected ) {
		$base_object = new Base_Object();
		$base_object->add_to( $value );

		$this->assertEquals( $expected, $base_object->get_to() );
	}

	/**
	 * Data provider for the magic add method.
	 *
	 * @return array The data provider.
	 */
	public function data_magic_add() {
		return array(
			array( 'value', array( 'value' ) ),
			array( array( 'value' ), array( 'value' ) ),
			array( array( 'value', 'value2' ), array( 'value', 'value2' ) ),
			array( array( 'value', 'value' ), array( 'value' ) ),
		);
	}

	/**
	 * Test init_from_json method.
	 *
	 * @covers ::init_from_json
	 */
	public function test_init_from_json() {
		$invalid_json = '{"@context":https:\/\/www.w3.org\/ns\/activitystreams",{"Hashtag":"as:Hashtag","sensitive":"as:sensitive"}],"id":"https:\/\/example.com\/2","type":"Note","content":"\u003Cp\u003EThis is another note\u003C\/p\u003E","contentMap":{"en":"\u003Cp\u003EThis is another note\u003C\/p\u003E"},"tag":[],"to":["https:\/\/www.w3.org\/ns\/activitystreams#Public"],"cc":[],"mediaType":"text\/html","sensitive":false}';
		$base_object  = Base_Object::init_from_json( $invalid_json );

		$this->assertInstanceOf( 'WP_Error', $base_object );
	}

	/**
	 * Test init_from_array method.
	 *
	 * @covers ::init_from_array
	 */
	public function test_init_from_array() {
		$test_data = array(
			'id'           => 'https://example.com/test',
			'type'         => 'Test',
			'name'         => 'Test Name',
			'summary'      => 'Test Summary',
			'content'      => 'Test Content',
			'published'    => '2024-03-20T12:00:00Z',
			'to'           => array( 'https://example.com/user1' ),
			'cc'           => array( 'https://example.com/user2' ),
			'attachment'   => array(
				array(
					'type' => 'Image',
					'url'  => 'https://example.com/image.jpg',
				),
			),
			'attributedTo' => 'https://example.com/author',
			'unsupported'  => 'unsupported',
		);

		$object = Base_Object::init_from_array( $test_data );

		// Test if all attributes are set correctly.
		$this->assertEquals( $test_data['id'], $object->get_id() );
		$this->assertEquals( $test_data['type'], $object->get_type() );
		$this->assertEquals( $test_data['name'], $object->get_name() );
		$this->assertEquals( $test_data['summary'], $object->get_summary() );
		$this->assertEquals( $test_data['content'], $object->get_content() );
		$this->assertEquals( $test_data['published'], $object->get_published() );
		$this->assertEquals( $test_data['to'], $object->get_to() );
		$this->assertEquals( $test_data['cc'], $object->get_cc() );
		$this->assertEquals( $test_data['attachment'], $object->get_attachment() );
		$this->assertEquals( $test_data['attributedTo'], $object->get_attributed_to() );
		$this->assertNull( $object->get_unsupported() );
	}

	/**
	 * Test that the Miscellaneous Terms context supplies the terms instead of inline copies.
	 *
	 * `Hashtag` and `sensitive` are defined by the context document, so redeclaring them
	 * inline would override it and mask any later refinement of those definitions.
	 *
	 * @see https://swicg.github.io/miscellany/
	 */
	public function test_json_ld_context_includes_miscellany() {
		$context = Base_Object::JSON_LD_CONTEXT;

		$this->assertContains( 'https://purl.archive.org/miscellany', $context );

		$inline = \end( $context );
		$this->assertIsArray( $inline );
		$this->assertArrayNotHasKey( 'Hashtag', $inline );
		$this->assertArrayNotHasKey( 'sensitive', $inline );
	}

	/**
	 * Posts carry FEP-2fa1 categories in `tag`: the FEP's context is named, and `Category` and
	 * `broader` are defined inline too, as its context URL serves no JSON-LD yet.
	 *
	 * @see https://w3id.org/fep/2fa1
	 */
	public function test_json_ld_context_includes_categories() {
		$context = Base_Object::JSON_LD_CONTEXT;

		$this->assertContains( 'https://w3id.org/fep/2fa1', $context );

		$inline = \end( $context );
		$this->assertSame( 'skos:Concept', $inline['Category'] );
		$this->assertSame( 'skos:broader', $inline['broader']['@id'] );
	}

	/**
	 * Quote properties serialize with their FEP-044f / Mastodon wire names and context terms.
	 *
	 * @covers \Activitypub\Activity\Generic_Object::to_array
	 */
	public function test_quote_properties_serialize_with_context() {
		$object = new Base_Object();
		$object->set_type( 'Note' );
		$object->set_quote( 'https://remote.example/notes/1' );
		$object->set_quote_uri( 'https://remote.example/notes/1' );
		$object->set__misskey_quote( 'https://remote.example/notes/1' );
		$object->set_quote_authorization( 'https://remote.example/stamps/1' );

		$array = $object->to_array();

		$this->assertSame( 'https://remote.example/notes/1', $array['quote'] );
		$this->assertSame( 'https://remote.example/notes/1', $array['quoteUri'] );
		$this->assertSame( 'https://remote.example/notes/1', $array['_misskey_quote'] );
		$this->assertSame( 'https://remote.example/stamps/1', $array['quoteAuthorization'] );

		$context = \end( $array['@context'] );
		$this->assertSame( 'https://w3id.org/fep/044f#', $context['fep044f'] );
		$this->assertSame(
			array(
				'@id'   => 'fep044f:quote',
				'@type' => '@id',
			),
			$context['quote']
		);
		$this->assertSame(
			array(
				'@id'   => 'fep044f:quoteAuthorization',
				'@type' => '@id',
			),
			$context['quoteAuthorization']
		);
		$this->assertSame( 'http://fedibird.com/ns#quoteUri', $context['quoteUri'] );
		$this->assertSame( 'https://misskey-hub.net/ns#_misskey_quote', $context['_misskey_quote'] );
	}
}
