<?php
/**
 * Test file for Activity Functions.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Activity\Base_Object;

use function Activitypub\extract_recipients_from_activity;
use function Activitypub\extract_recipients_from_activity_property;
use function Activitypub\get_activity_visibility;
use function Activitypub\get_id_hash;
use function Activitypub\get_stored_id_forms;
use function Activitypub\is_reference;
use function Activitypub\unescape_guid;

/**
 * Test class for Activity Functions.
 */
class Test_Functions_Activity extends \WP_UnitTestCase {
	use Uri_Test_Cases;

	/**
	 * Test object_to_uri.
	 *
	 * @dataProvider object_to_uri_provider
	 * @covers \Activitypub\object_to_uri
	 *
	 * @param mixed $input  The input to test.
	 * @param mixed $output The expected output.
	 */
	public function test_object_to_uri( $input, $output ) {
		$this->assertSame( $output, \Activitypub\object_to_uri( $input ) );
	}

	/**
	 * Data provider for test_object_to_uri.
	 *
	 * @return array[]
	 */
	public function object_to_uri_provider() {
		$object = new Base_Object();
		$object->set_id( 'https://example.com/note' );
		$image = new Base_Object();
		$image->set_type( 'Image' );
		$image->set_url( 'https://example.com/photo.jpg' );
		return array(
			array( $object, 'https://example.com/note' ),
			array( array( $object ), 'https://example.com/note' ),
			array( $image, 'https://example.com/photo.jpg' ),
			array( 42, null ),
			array( array( 'type' => 'Mention' ), null ),
			array( array( 'type' => 'Audio' ), null ),
			array( array( 'type' => 'Video' ), null ),
			array( array( 'type' => 'Document' ), null ),
			array( true, null ),
			array( false, null ),
			array( 0, null ),
			array( 1.5, null ),
			array( new \stdClass(), null ),
			array( array(), null ),
			array( array( 42 ), null ),
			array( array( true ), null ),
			array(
				array(
					'type' => 'Image',
					'url'  => 42,
				),
				null,
			),
			array(
				array(
					'type' => 'Image',
					'url'  => true,
				),
				null,
			),
			array( array( 'type' => 'Image' ), null ),
			array(
				array(
					'type' => 'Image',
					'url'  => array(
						'type' => 'Image',
						'url'  => 42,
					),
				),
				null,
			),
			array(
				array(
					'type' => 'Image',
					'url'  => array( 42 ),
				),
				null,
			),
			array(
				array(
					'type' => 'Link',
					'href' => 42,
				),
				null,
			),
			array( array( 'type' => 'Link' ), null ),
			array( array( 'id' => true ), null ),
			array( array( 'href' => array( 'https://example.com' ) ), null ),
			array( null, null ),
			array( 'https://example.com', 'https://example.com' ),
			array( array( 'https://example.com' ), 'https://example.com' ),
			array(
				array(
					'https://example.com',
					'https://example.org',
				),
				'https://example.com',
			),
			array(
				array(
					'type' => 'Link',
					'href' => 'https://example.com',
				),
				'https://example.com',
			),
			array(
				array(
					array(
						'type' => 'Link',
						'href' => 'https://example.com',
					),
					array(
						'type' => 'Link',
						'href' => 'https://example.org',
					),
				),
				'https://example.com',
			),
			array(
				array(
					'type' => 'Actor',
					'id'   => 'https://example.com',
				),
				'https://example.com',
			),
			array(
				array(
					array(
						'type' => 'Actor',
						'id'   => 'https://example.com',
					),
					array(
						'type' => 'Actor',
						'id'   => 'https://example.org',
					),
				),
				'https://example.com',
			),
			array(
				array(
					'type' => 'Activity',
					'id'   => 'https://example.com',
				),
				'https://example.com',
			),
			array(
				array(
					'type'                 => 'FeaturedItem',
					'featuredObject'       => 'https://example.com/users/alice',
					'featureAuthorization' => 'https://example.com/users/alice/stamps/1',
				),
				'https://example.com/users/alice',
			),
			array(
				array(
					'type' => 'FeaturedItem',
				),
				null,
			),
			// Default fallback: object with url but no id.
			array(
				array(
					'type' => 'Unknown',
					'url'  => 'https://example.com/image.jpg',
				),
				'https://example.com/image.jpg',
			),
			// Default fallback: object with href but no id or url.
			array(
				array(
					'type' => 'Unknown',
					'href' => 'https://example.com/link',
				),
				'https://example.com/link',
			),
			// Default fallback: object with no id, url, or href.
			array(
				array(
					'type' => 'Unknown',
				),
				null,
			),
		);
	}

	/**
	 * Test object_to_id.
	 *
	 * @dataProvider object_to_id_provider
	 * @covers \Activitypub\object_to_id
	 *
	 * @param mixed $input  The input to test.
	 * @param mixed $output The expected output.
	 */
	public function test_object_to_id( $input, $output ) {
		$this->assertSame( $output, \Activitypub\object_to_id( $input ) );
	}

	/**
	 * Data provider for test_object_to_id.
	 *
	 * @return array[]
	 */
	public function object_to_id_provider() {
		$object = new Base_Object();
		$object->set_id( 'https://example.com/note' );
		$image = new Base_Object();
		$image->set_type( 'Image' );
		$image->set_id( 'https://example.com/photo' );
		$image->set_url( 'https://cdn.example/photo.jpg' );

		return array(
			'string'                => array( 'https://example.com/note', 'https://example.com/note' ),
			'object'                => array( $object, 'https://example.com/note' ),
			'list'                  => array( array( $object ), 'https://example.com/note' ),
			'image object'          => array( $image, 'https://example.com/photo' ),
			'image with id and url' => array(
				array(
					'id'   => 'https://example.com/photo',
					'type' => 'Image',
					'url'  => 'https://cdn.example/photo.jpg',
				),
				'https://example.com/photo',
			),
			'image without id'      => array(
				array(
					'type' => 'Image',
					'url'  => 'https://cdn.example/photo.jpg',
				),
				null,
			),
			'note without id'       => array(
				array(
					'type' => 'Note',
					'url'  => 'https://example.com/note',
				),
				null,
			),
			'link'                  => array(
				array(
					'type' => 'Link',
					'href' => 'https://example.com/note',
				),
				'https://example.com/note',
			),
			'mention'               => array(
				array(
					'type' => 'Mention',
					'href' => 'https://example.com/users/alice',
				),
				'https://example.com/users/alice',
			),
			'id is not a string'    => array( array( 'id' => 42 ), null ),
			'empty array'           => array( array(), null ),
			'integer'               => array( 42, null ),
			'object without array'  => array( new \stdClass(), null ),
		);
	}

	/**
	 * Objects are compared by their id, not by the url a media object names.
	 *
	 * @covers \Activitypub\is_same_host
	 * @covers \Activitypub\is_same_actor
	 */
	public function test_objects_are_compared_by_their_id() {
		$image = array(
			'id'   => 'https://remote.example/users/alice',
			'type' => 'Image',
			'url'  => 'https://cdn.example/users/alice',
		);

		$this->assertTrue( \Activitypub\is_same_host( $image, 'https://remote.example/notes/1' ) );
		$this->assertFalse( \Activitypub\is_same_host( $image, 'https://cdn.example/notes/1' ) );
		$this->assertTrue( \Activitypub\is_same_actor( $image, 'https://remote.example/users/alice' ) );
		$this->assertFalse( \Activitypub\is_same_actor( $image, 'https://cdn.example/users/alice' ) );
	}

	/**
	 * Test is_activity with array input.
	 *
	 * @covers \Activitypub\is_activity
	 *
	 * @dataProvider is_activity_data
	 *
	 * @param mixed $activity The activity object.
	 * @param bool  $expected The expected result.
	 */
	public function test_is_activity( $activity, $expected ) {
		$this->assertEquals( $expected, \Activitypub\is_activity( $activity ) );
	}

	/**
	 * Data provider for test_is_activity.
	 *
	 * @return array[]
	 */
	public function is_activity_data() {
		// Test Activity object.
		$create = new \Activitypub\Activity\Activity();
		$create->set_type( 'Create' );

		// Test Base_Object.
		$note = new \Activitypub\Activity\Base_Object();
		$note->set_type( 'Note' );

		return array(
			array( array( 'type' => 'Create' ), true ),
			array( array( 'type' => 'Update' ), true ),
			array( array( 'type' => 'Delete' ), true ),
			array( array( 'type' => 'Follow' ), true ),
			array( array( 'type' => 'Accept' ), true ),
			array( array( 'type' => 'Reject' ), true ),
			array( array( 'type' => 'Add' ), true ),
			array( array( 'type' => 'Remove' ), true ),
			array( array( 'type' => 'Like' ), true ),
			array( array( 'type' => 'Announce' ), true ),
			array( array( 'type' => 'Undo' ), true ),
			array( array( 'type' => 'Note' ), false ),
			array( array( 'type' => 'Article' ), false ),
			array( array( 'type' => 'Person' ), false ),
			array( array( 'type' => 'Image' ), false ),
			array( array( 'type' => 'Video' ), false ),
			array( array( 'type' => 'Audio' ), false ),
			array( array( 'type' => '' ), false ),
			array( array( 'type' => null ), false ),
			array( array(), false ),
			array( $create, true ),
			array( $note, false ),
			array( 'string', false ),
			array( 123, false ),
			array( true, false ),
			array( false, false ),
			array( null, false ),
			array( new \stdClass(), false ),
		);
	}

	/**
	 * Test is_activity_object with array input.
	 *
	 * @covers \Activitypub\is_activity_object
	 *
	 * @dataProvider is_activity_object_data
	 *
	 * @param mixed $activity The activity object.
	 * @param bool  $expected The expected result.
	 */
	public function test_is_activity_object( $activity, $expected ) {
		$this->assertEquals( $expected, \Activitypub\is_activity_object( $activity ) );
	}

	/**
	 * Data provider for test_is_activity_object.
	 *
	 * @return array[][]
	 */
	public function is_activity_object_data() {
		// Test Activity object.
		$create = new \Activitypub\Activity\Activity();
		$create->set_type( 'Create' );

		// Test Base_Object.
		$note = new \Activitypub\Activity\Base_Object();
		$note->set_type( 'Note' );

		return array(
			array( array( 'type' => 'Article' ), true ),
			array( array( 'type' => 'Image' ), true ),
			array( array( 'type' => 'Video' ), true ),
			array( array( 'type' => 'Audio' ), true ),
			array( array( 'type' => '' ), false ),
			array( array( 'type' => null ), false ),
			array( array(), false ),
			array( $create, false ),
			array( $note, true ),
			array( 'string', false ),
			array( 123, false ),
			array( true, false ),
			array( false, false ),
			array( null, false ),
			array( new \stdClass(), false ),
		);
	}

	/**
	 * Test is_activity with invalid input.
	 *
	 * @covers \Activitypub\is_activity
	 */
	public function test_is_activity_with_invalid_input() {
		$invalid_inputs = array(
			'string',
			123,
			true,
			false,
			null,
			new \stdClass(),
		);

		foreach ( $invalid_inputs as $input ) {
			$this->assertFalse(
				\Activitypub\is_activity( $input ),
				sprintf( 'Input of type %s should be invalid', gettype( $input ) )
			);
		}
	}

	/**
	 * Test whether an activity is public.
	 *
	 * @dataProvider public_activity_provider
	 *
	 * @param array $data  The data.
	 * @param bool  $check The check.
	 */
	public function test_is_activity_public( $data, $check ) {
		$this->assertEquals( $check, \Activitypub\is_activity_public( $data ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public function public_activity_provider() {
		return array(
			array(
				array(
					'type'   => 'Create',
					'cc'     => array(
						'https://example.org/@test',
						'https://example.com/@test2',
					),
					'to'     => 'https://www.w3.org/ns/activitystreams#Public',
					'object' => array(),
				),
				true,
			),
			array(
				array(
					'type'   => 'Create',
					'cc'     => array(
						'https://example.org/@test',
						'https://example.com/@test2',
					),
					'to'     => array(
						'https://www.w3.org/ns/activitystreams#Public',
					),
					'object' => array(),
				),
				true,
			),
			array(
				array(
					'type'   => 'Create',
					'cc'     => array(
						'https://example.org/@test',
						'https://example.com/@test2',
					),
					'object' => array(),
				),
				false,
			),
			array(
				array(
					'type'   => 'Create',
					'cc'     => array(
						'https://example.org/@test',
						'https://example.com/@test2',
					),
					'object' => array(
						'to' => 'https://www.w3.org/ns/activitystreams#Public',
					),
				),
				true,
			),
			array(
				array(
					'type'   => 'Create',
					'cc'     => array(
						'https://example.org/@test',
						'https://example.com/@test2',
					),
					'object' => array(
						'to' => array(
							'https://www.w3.org/ns/activitystreams#Public',
						),
					),
				),
				true,
			),
			array(
				array(
					'type'   => 'Create',
					'cc'     => array(
						'https://example.org/@test',
						'https://example.com/@test2',
					),
					'object' => array(
						'cc' => array(
							'https://www.w3.org/ns/activitystreams#Public',
						),
					),
				),
				false,
			),
			array(
				array(
					'type'   => 'Create',
					'cc'     => array(
						'https://example.org/@test',
						'https://www.w3.org/ns/activitystreams#Public',
					),
					'object' => 'https://example.com',
				),
				true,
			),
			array(
				array(
					'type'   => 'Create',
					'object' => array(
						'to' => 'https://www.w3.org/ns/activitystreams#Public',
					),
				),
				true,
			),
			array(
				array(
					'type'   => 'Create',
					'object' => array(
						'cc' => 'https://www.w3.org/ns/activitystreams#Public',
					),
				),
				true,
			),
			array(
				array(
					'type'   => 'Create',
					'object' => array(
						'monkey' => 'https://www.w3.org/ns/activitystreams#Public',
					),
				),
				false,
			),
			array(
				array(
					'type'   => 'Create',
					'to'     => 'http://www.w3.org/ns/activitystreams#Public',
					'cc'     => 'http://www.w3.org/ns/activitystreams#Public',
					'object' => '',
				),
				false,
			),
			array(
				array(
					'type'   => 'Create',
					'to'     => array( 'http://www.w3.org/ns/activitystreams#Public' ),
					'cc'     => array( 'http://www.w3.org/ns/activitystreams#Public' ),
					'object' => '',
				),
				false,
			),
			array(
				array(
					'type'   => 'Create',
					'to'     => 'as:Public',
					'cc'     => '',
					'object' => '',
				),
				true,
			),
			array(
				array(
					'type'   => 'Create',
					'to'     => '',
					'cc'     => 'as:Public',
					'object' => '',
				),
				true,
			),
			array(
				array(
					'type'   => 'Create',
					'to'     => '',
					'cc'     => 'Public',
					'object' => '',
				),
				true,
			),
		);
	}

	/**
	 * Data provider for testing extract_recipients_from_activity_property.
	 *
	 * @return array Test data sets.
	 */
	public function data_provider_extract_recipients() {
		return array(
			'simple_string_recipient'                 => array(
				'data'      => array(
					'type' => 'Create',
					'to'   => 'https://example.com/users/alice',
				),
				'attribute' => 'to',
				'expected'  => array( 'https://example.com/users/alice' ),
			),
			'array_of_recipients'                     => array(
				'data'      => array(
					'type' => 'Create',
					'to'   => array(
						'https://example.com/users/alice',
						'https://example.com/users/bob',
					),
				),
				'attribute' => 'to',
				'expected'  => array(
					'https://example.com/users/alice',
					'https://example.com/users/bob',
				),
			),
			'object_recipients_with_id'               => array(
				'data'      => array(
					'type' => 'Create',
					'cc'   => array(
						array( 'id' => 'https://example.com/users/charlie' ),
						array( 'id' => 'https://example.com/users/diana' ),
					),
				),
				'attribute' => 'cc',
				'expected'  => array(
					'https://example.com/users/charlie',
					'https://example.com/users/diana',
				),
			),
			'mixed_recipients'                        => array(
				'data'      => array(
					'type' => 'Create',
					'bcc'  => array(
						'https://example.com/users/eve',
						array( 'id' => 'https://example.com/users/frank' ),
					),
				),
				'attribute' => 'bcc',
				'expected'  => array(
					'https://example.com/users/eve',
					'https://example.com/users/frank',
				),
			),
			'recipients_in_object'                    => array(
				'data'      => array(
					'type'   => 'Create',
					'object' => array(
						'to' => 'https://example.com/users/grace',
					),
				),
				'attribute' => 'to',
				'expected'  => array( 'https://example.com/users/grace' ),
			),
			'recipients_in_both_main_and_object'      => array(
				'data'      => array(
					'type'   => 'Create',
					'to'     => 'https://example.com/users/henry',
					'object' => array(
						'to' => 'https://example.com/users/iris',
					),
				),
				'attribute' => 'to',
				'expected'  => array(
					'https://example.com/users/henry',
				),
			),
			'duplicate_recipients'                    => array(
				'data'      => array(
					'type' => 'Create',
					'to'   => array(
						'https://example.com/users/jack',
						'https://example.com/users/jack', // Duplicate.
					),
				),
				'attribute' => 'to',
				'expected'  => array( 'https://example.com/users/jack' ), // Should be unique.
			),
			'no_recipients'                           => array(
				'data'      => array(
					'type' => 'Create',
					'cc'   => array(),
				),
				'attribute' => 'to', // Different attribute.
				'expected'  => array(),
			),
			'empty_data'                              => array(
				'data'      => array(
					'type' => 'Create',
				),
				'attribute' => 'to',
				'expected'  => array(),
			),
			'object_with_id'                          => array(
				'data'      => array(
					'type' => 'Create',
					'to'   => array(
						array(
							'id'   => 'https://example.com/users/kate',
							'type' => 'Person',
							'name' => 'Kate',
						),
					),
				),
				'attribute' => 'to',
				'expected'  => array(
					'https://example.com/users/kate',
				), // Should be ignored.
			),
			'public_recipients'                       => array(
				'data'      => array(
					'type' => 'Create',
					'to'   => array(
						'https://www.w3.org/ns/activitystreams#Public',
						'https://example.com/users/liam',
					),
				),
				'attribute' => 'to',
				'expected'  => array(
					'https://www.w3.org/ns/activitystreams#Public',
					'https://example.com/users/liam',
				),
			),
			'audience_attribute'                      => array(
				'data'      => array(
					'type'     => 'Create',
					'audience' => 'https://example.com/groups/followers',
				),
				'attribute' => 'audience',
				'expected'  => array( 'https://example.com/groups/followers' ),
			),
			'recipients_in_instrument_to'             => array(
				'data'      => array(
					'type'       => 'QuoteRequest',
					'actor'      => 'https://example.com/users/alice',
					'object'     => 'https://example.org/posts/123',
					'instrument' => array(
						'type' => 'Note',
						'to'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					),
				),
				'attribute' => 'to',
				'expected'  => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			),
			'recipients_in_instrument_cc'             => array(
				'data'      => array(
					'type'       => 'QuoteRequest',
					'actor'      => 'https://example.com/users/alice',
					'object'     => 'https://example.org/posts/123',
					'instrument' => array(
						'type' => 'Note',
						'cc'   => array( 'https://example.com/users/alice/followers' ),
					),
				),
				'attribute' => 'cc',
				'expected'  => array( 'https://example.com/users/alice/followers' ),
			),
			'activity_level_takes_precedence_over_instrument' => array(
				'data'      => array(
					'type'       => 'QuoteRequest',
					'actor'      => 'https://example.com/users/alice',
					'object'     => 'https://example.org/posts/123',
					'to'         => array( 'https://example.org/users/bob' ),
					'instrument' => array(
						'type' => 'Note',
						'to'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					),
				),
				'attribute' => 'to',
				'expected'  => array( 'https://example.org/users/bob' ),
			),
			'object_takes_precedence_over_instrument' => array(
				'data'      => array(
					'type'       => 'QuoteRequest',
					'actor'      => 'https://example.com/users/alice',
					'object'     => array(
						'id' => 'https://example.org/posts/123',
						'to' => array( 'https://example.org/users/charlie' ),
					),
					'instrument' => array(
						'type' => 'Note',
						'to'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					),
				),
				'attribute' => 'to',
				'expected'  => array( 'https://example.org/users/charlie' ),
			),
		);
	}

	/**
	 * An Accept/Reject wrapping a Follow is addressed through the embedded Follow's actor.
	 *
	 * @covers \Activitypub\extract_recipients_from_activity
	 *
	 * @dataProvider accept_reject_recipient_provider
	 *
	 * @param array $data     The activity data.
	 * @param array $expected The expected recipients.
	 */
	public function test_extract_recipients_from_activity_accept_reject( $data, $expected ) {
		$this->assertSame( $expected, extract_recipients_from_activity( $data ) );
	}

	/**
	 * Data provider for test_extract_recipients_from_activity_accept_reject.
	 *
	 * @return array[]
	 */
	public function accept_reject_recipient_provider() {
		$wrapped_follow = array(
			'type'   => 'Follow',
			'actor'  => 'https://local.example/users/alice',
			'object' => 'https://remote.example/users/news',
		);

		return array(
			'accept uses embedded Follow actor'   => array(
				array(
					'type'   => 'Accept',
					'actor'  => 'https://remote.example/users/news',
					'object' => $wrapped_follow,
				),
				array( 'https://local.example/users/alice' ),
			),
			'reject uses embedded Follow actor'   => array(
				array(
					'type'   => 'Reject',
					'actor'  => 'https://remote.example/users/news',
					'object' => $wrapped_follow,
				),
				array( 'https://local.example/users/alice' ),
			),
			'string object has no embedded actor' => array(
				array(
					'type'   => 'Accept',
					'actor'  => 'https://remote.example/users/news',
					'object' => 'https://local.example/?post_type=ap_outbox&p=123',
				),
				array(),
			),
			'non-response type is unaffected'     => array(
				array(
					'type'   => 'Create',
					'object' => array( 'actor' => 'https://local.example/users/alice' ),
				),
				array(),
			),
		);
	}

	/**
	 * Test extract_recipients_from_activity_property function.
	 *
	 * @dataProvider data_provider_extract_recipients
	 *
	 * @param array  $data      The activity data.
	 * @param string $attribute The attribute to extract.
	 * @param array  $expected  The expected recipients.
	 */
	public function test_extract_recipients_from_activity_property( $data, $attribute, $expected ) {
		$actual = extract_recipients_from_activity_property( $attribute, $data );

		// Sort both arrays to ensure order doesn't matter in comparison.
		sort( $expected );
		sort( $actual );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Test extract_recipients_from_activity_attribute function.
	 *
	 * @dataProvider data_provider_extract_recipients
	 *
	 * @param array  $data      The activity data.
	 * @param string $attribute The attribute to extract.
	 * @param array  $expected  The expected recipients.
	 */
	public function test_extract_recipients_from_activity( $data, $attribute, $expected ) {
		$actual = extract_recipients_from_activity( $data );

		// Sort both arrays to ensure order doesn't matter in comparison.
		sort( $expected );
		sort( $actual );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Test that the function returns unique recipients.
	 */
	public function test_unique_recipients() {
		$data   = array(
			'to'     => array(
				'https://example.com/users/alice',
				'https://example.com/users/alice', // Duplicate.
			),
			'object' => array(
				'to' => 'https://example.com/users/alice', // Another duplicate.
			),
		);
		$actual = extract_recipients_from_activity_property( 'to', $data );

		$this->assertSame( array( 'https://example.com/users/alice' ), $actual );
		$this->assertCount( 1, $actual, 'Should return unique recipients only.' );
	}

	/**
	 * Test that the function returns unique recipients from extract_recipients_from_activity.
	 */
	public function test_unique_recipients_from_activity() {
		$data   = array(
			'type'   => 'Create',
			'to'     => array(
				'https://example.com/users/alice',
				'https://example.com/users/alice', // Duplicate.
			),
			'object' => array(
				'to' => 'https://example.com/users/alice', // Another duplicate.
			),
		);
		$actual = extract_recipients_from_activity( $data );
		$this->assertSame( array( 'https://example.com/users/alice' ), $actual );
		$this->assertCount( 1, $actual, 'Should return unique recipients only.' );
	}

	/**
	 * Data provider for visibility determination tests.
	 *
	 * @return array
	 */
	public function visibility_data_provider() {
		return array(
			// Public visibility - 'to' contains public identifier.
			array(
				'activity'    => array(
					'type' => 'Create',
					'to'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					'cc'   => array(),
				),
				'expected'    => ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC,
				'description' => 'Public visibility via to field',
			),
			// Quiet public visibility - 'cc' contains public identifier.
			array(
				'activity'    => array(
					'type' => 'Create',
					'to'   => array( 'https://example.com/user/123' ),
					'cc'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				),
				'expected'    => ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC,
				'description' => 'Quiet public visibility via cc field',
			),
			// Private visibility - no public identifiers.
			array(
				'activity'    => array(
					'type' => 'Create',
					'to'   => array( 'https://example.com/user/123' ),
					'cc'   => array( 'https://example.com/user/456' ),
				),
				'expected'    => ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE,
				'description' => 'Private visibility',
			),
			// Special activity types always private - Accept.
			array(
				'activity'    => array(
					'type' => 'Accept',
					'to'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					'cc'   => array(),
				),
				'expected'    => ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE,
				'description' => 'Accept activity always private',
			),
			// Special activity types always private - Delete.
			array(
				'activity'    => array(
					'type' => 'Delete',
					'to'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					'cc'   => array(),
				),
				'expected'    => ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE,
				'description' => 'Delete activity always private',
			),
			// Special activity types always private - Follow.
			array(
				'activity'    => array(
					'type' => 'Follow',
					'to'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					'cc'   => array(),
				),
				'expected'    => ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE,
				'description' => 'Follow activity always private',
			),
			// Alternative public identifier - as:Public.
			array(
				'activity'    => array(
					'type' => 'Create',
					'to'   => array( 'as:Public' ),
					'cc'   => array(),
				),
				'expected'    => ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC,
				'description' => 'Public visibility via as:Public identifier',
			),
			// Empty activity - no recipients means private per spec Section 7.1.
			array(
				'activity'    => array(
					'type' => 'Create',
				),
				'expected'    => ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE,
				'description' => 'Empty activity (no recipients) is treated as private per spec',
			),
		);
	}

	/**
	 * Test get_activity_visibility function.
	 *
	 * @dataProvider visibility_data_provider
	 *
	 * @param array  $activity    The activity data.
	 * @param string $expected    Expected visibility level.
	 * @param string $description Test description.
	 */
	public function test_get_activity_visibility( $activity, $expected, $description ) {
		$result = get_activity_visibility( $activity );
		$this->assertSame( $expected, $result, $description );
	}

	/**
	 * Test get_activity_visibility with minimal activity data.
	 */
	public function test_get_activity_visibility_with_minimal_activity() {
		$activity = array(
			'type' => 'Create',
			'to'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'cc'   => array(),
		);

		$result = get_activity_visibility( $activity );
		$this->assertSame( ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC, $result, 'Should work with minimal activity data' );
	}

	/**
	 * Test is_activity_reply function with inReplyTo.
	 *
	 * @covers \Activitypub\is_activity_reply
	 */
	public function test_is_activity_reply_with_in_reply_to() {
		$activity = array(
			'type'   => 'Create',
			'object' => array(
				'type'      => 'Note',
				'content'   => 'This is a reply',
				'inReplyTo' => 'https://example.com/post/123',
			),
		);

		$this->assertTrue( \Activitypub\is_activity_reply( $activity ) );
	}

	/**
	 * Test is_activity_reply returns false for non-reply.
	 *
	 * @covers \Activitypub\is_activity_reply
	 */
	public function test_is_activity_reply_returns_false_for_non_reply() {
		$activity = array(
			'type'   => 'Create',
			'object' => array(
				'type'    => 'Note',
				'content' => 'Just a regular post',
			),
		);

		$this->assertFalse( \Activitypub\is_activity_reply( $activity ) );
	}

	/**
	 * Test is_quote_activity function with quote property.
	 *
	 * @covers \Activitypub\is_quote_activity
	 */
	public function test_is_quote_activity_with_quote() {
		$activity = array(
			'type'   => 'Create',
			'object' => array(
				'type'    => 'Note',
				'content' => '<p class="quote-inline">RE: <a href="https://example.com/post">Post</a></p><p>My comment</p>',
				'quote'   => 'https://example.com/post',
			),
		);

		$this->assertTrue( \Activitypub\is_quote_activity( $activity ) );
	}

	/**
	 * Test is_quote_activity function with quoteUrl property.
	 *
	 * @covers \Activitypub\is_quote_activity
	 */
	public function test_is_quote_activity_with_quote_url() {
		$activity = array(
			'type'   => 'Create',
			'object' => array(
				'type'     => 'Note',
				'content'  => '<p>My comment</p>',
				'quoteUrl' => 'https://example.com/post',
			),
		);

		$this->assertTrue( \Activitypub\is_quote_activity( $activity ) );
	}

	/**
	 * Test is_quote_activity function with quoteUri property.
	 *
	 * @covers \Activitypub\is_quote_activity
	 */
	public function test_is_quote_activity_with_quote_uri() {
		$activity = array(
			'type'   => 'Create',
			'object' => array(
				'type'     => 'Note',
				'content'  => '<p>My comment</p>',
				'quoteUri' => 'https://example.com/post',
			),
		);

		$this->assertTrue( \Activitypub\is_quote_activity( $activity ) );
	}

	/**
	 * Test is_quote_activity function with _misskey_quote property.
	 *
	 * @covers \Activitypub\is_quote_activity
	 */
	public function test_is_quote_activity_with_misskey_quote() {
		$activity = array(
			'type'   => 'Create',
			'object' => array(
				'type'           => 'Note',
				'content'        => '<p>My comment</p>',
				'_misskey_quote' => 'https://example.com/post',
			),
		);

		$this->assertTrue( \Activitypub\is_quote_activity( $activity ) );
	}

	/**
	 * Test is_quote_activity returns false for non-quote.
	 *
	 * @covers \Activitypub\is_quote_activity
	 */
	public function test_is_quote_activity_returns_false_for_non_quote() {
		$activity = array(
			'type'   => 'Create',
			'object' => array(
				'type'    => 'Note',
				'content' => 'Just a regular post',
			),
		);

		$this->assertFalse( \Activitypub\is_quote_activity( $activity ) );
	}

	/**
	 * Test that extract_recipients_from_activity correctly extracts recipients
	 * from a QuoteRequest activity where addressing is only in the instrument
	 * (the Note being quoted), matching how Mastodon sends QuoteRequests.
	 *
	 * @covers \Activitypub\extract_recipients_from_activity
	 * @covers \Activitypub\extract_recipients_from_activity_property
	 */
	public function test_extract_recipients_from_quote_request_with_instrument() {
		// QuoteRequest activities have addressing in the instrument (the quoting Note),
		// not at the activity level. This matches how Mastodon sends QuoteRequests.
		$quote_request = array(
			'@context'   => array(
				'https://www.w3.org/ns/activitystreams',
				array(
					'toot'         => 'http://joinmastodon.org/ns#',
					'QuoteRequest' => 'toot:QuoteRequest',
				),
			),
			'id'         => 'https://remote.example.com/users/alice/quote_requests/123',
			'type'       => 'QuoteRequest',
			'object'     => 'https://example.org/posts/456',
			'actor'      => 'https://remote.example.com/users/alice',
			'instrument' => array(
				'id'           => 'https://remote.example.com/users/alice/statuses/789',
				'type'         => 'Note',
				'published'    => '2025-01-14T09:26:53Z',
				'url'          => 'https://remote.example.com/@alice/789',
				'attributedTo' => 'https://remote.example.com/users/alice',
				'to'           => array(
					'https://www.w3.org/ns/activitystreams#Public',
				),
				'cc'           => array(
					'https://remote.example.com/users/alice/followers',
				),
				'content'      => '<p>A quote post</p>',
				'quote'        => 'https://example.org/posts/456',
			),
		);

		$recipients = extract_recipients_from_activity( $quote_request );

		// Should extract recipients from instrument since activity level has none.
		$this->assertContains(
			'https://www.w3.org/ns/activitystreams#Public',
			$recipients,
			'Should extract public recipient from instrument.to'
		);
		$this->assertContains(
			'https://remote.example.com/users/alice/followers',
			$recipients,
			'Should extract followers from instrument.cc'
		);
	}

	/**
	 * Test that QuoteRequest with no addressing at activity level but
	 * with addressing in instrument can be detected as public.
	 *
	 * @covers \Activitypub\is_activity_public
	 */
	public function test_quote_request_is_public_via_instrument() {
		$quote_request = array(
			'type'       => 'QuoteRequest',
			'object'     => 'https://example.org/posts/123',
			'actor'      => 'https://example.com/users/alice',
			'instrument' => array(
				'type' => 'Note',
				'to'   => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'cc'   => array( 'https://example.com/users/alice/followers' ),
			),
		);

		$this->assertTrue(
			\Activitypub\is_activity_public( $quote_request ),
			'QuoteRequest should be detected as public when instrument.to contains public identifier'
		);
	}

	/**
	 * The canonical id-vs-url guard used before every remote-object cache write.
	 *
	 * @dataProvider id_matches_url_provider
	 * @covers \Activitypub\id_matches_url
	 *
	 * @param array|string $item     The fetched object or its id.
	 * @param string       $url      The URL it was served from.
	 * @param bool         $expected Whether the id equals the URL.
	 */
	public function test_id_matches_url( $item, $url, $expected ) {
		$this->assertSame( $expected, \Activitypub\id_matches_url( $item, $url ) );
	}

	/**
	 * Data provider for the id-vs-url guard.
	 *
	 * @return array[]
	 */
	public function id_matches_url_provider() {
		return array(
			'exact match'            => array( 'https://good.example.com/users/alice', 'https://good.example.com/users/alice', true ),
			'fragment ignored'       => array( 'https://good.example.com/users/alice#main-key', 'https://good.example.com/users/alice', true ),
			'trailing slash ignored' => array( 'https://good.example.com/users/alice/', 'https://good.example.com/users/alice', true ),
			'object array id'        => array( array( 'id' => 'https://good.example.com/users/alice', 'type' => 'Person' ), 'https://good.example.com/users/alice', true ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			'no id, matching url'    => array( array( 'url' => 'https://good.example.com/users/alice', 'type' => 'Person' ), 'https://good.example.com/users/alice', false ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			'same host, diff path'   => array( 'https://good.example.com/@alice', 'https://good.example.com/users/alice', false ),
			'cross host'             => array( 'https://good.example.com/users/alice', 'https://other.example.com/mismatched', false ),
			'scheme mismatch'        => array( 'http://good.example.com/users/alice', 'https://good.example.com/users/alice', false ),
			'empty id'               => array( '', 'https://good.example.com/x', false ),
			'empty source'           => array( 'https://good.example.com/users/alice', '', false ),
		);
	}

	/**
	 * Test normalize_actor_uri.
	 *
	 * @dataProvider normalize_actor_uri_provider
	 * @covers \Activitypub\normalize_actor_uri
	 *
	 * @param string $uri      The URI to normalize.
	 * @param string $expected The expected result.
	 */
	public function test_normalize_actor_uri( $uri, $expected ) {
		$this->assertSame( $expected, \Activitypub\normalize_actor_uri( $uri ) );
	}

	/**
	 * Data provider for normalize_actor_uri.
	 *
	 * @return array[]
	 */
	public function normalize_actor_uri_provider() {
		$canonical = 'https://example.com/users/alice';

		return array(
			// A fragment on a handle would otherwise survive and slip past a block on the handle.
			'handle fragment stripped' => array( 'acct:user@example.com#x', 'user@example.com' ),
			'bare handle fragment'     => array( 'user@example.com#x', 'user@example.com' ),
			'url fragment stripped'    => array( 'https://example.com/users/alice#main-key', 'https://example.com/users/alice' ),
			'unchanged'                => array( $canonical, $canonical ),
			'trailing slash'           => array( 'https://example.com/users/alice/', $canonical ),
			'fragment'                 => array( 'https://example.com/users/alice#main-key', $canonical ),
			'host case'                => array( 'https://EXAMPLE.com/users/alice', $canonical ),
			'scheme case'              => array( 'HTTPS://example.com/users/alice', $canonical ),
			'default port'             => array( 'https://example.com:443/users/alice', $canonical ),
			'non default port kept'    => array( 'https://example.com:8443/users/alice', 'https://example.com:8443/users/alice' ),
			'path case kept'           => array( 'https://example.com/users/Alice', 'https://example.com/users/Alice' ),
			'query kept'               => array( 'https://example.com/users/alice?x=1', 'https://example.com/users/alice?x=1' ),
			'slash before query'       => array( 'https://example.com/users/alice/?x=1', 'https://example.com/users/alice?x=1' ),
			'slash inside query'       => array( 'https://example.com/users/alice?x=1/', 'https://example.com/users/alice?x=1/' ),
			'acct identifier'          => array( 'acct:alice@example.com', 'alice@example.com' ),
			'acct host case'           => array( 'acct:alice@EXAMPLE.com', 'alice@example.com' ),
			'bare handle'              => array( 'alice@example.com', 'alice@example.com' ),
			'mastodon handle'          => array( '@alice@example.com', 'alice@example.com' ),
			'uppercase acct scheme'    => array( 'ACCT:alice@example.com', 'alice@example.com' ),
			'acct trailing dot'        => array( 'acct:alice@example.com.', 'alice@example.com' ),
			'scheme relative'          => array( '//example.com/users/alice', '//example.com/users/alice' ),
			'unlisted scheme port'     => array( 'web3://example.com:0/x', 'web3://example.com:0/x' ),
			'empty'                    => array( '', '' ),
		);
	}

	/**
	 * Test that an ID always gets the same hash.
	 *
	 * @covers \Activitypub\get_id_hash
	 * @dataProvider uri_provider
	 *
	 * @param string $uri The ID.
	 */
	public function test_get_id_hash( $uri ) {
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', get_id_hash( $uri ) );
		$this->assertSame( get_id_hash( $uri ), get_id_hash( \esc_url_raw( $uri ) ), 'A sanitized ID must get the same hash.' );
	}

	/**
	 * Test that IDs the database collation treats as equal get different hashes.
	 *
	 * @covers \Activitypub\get_id_hash
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_get_id_hash_differs_for_lookalikes( $stored, $requested ) {
		$this->assertNotSame( get_id_hash( $stored ), get_id_hash( $requested ) );
	}

	/**
	 * The guid forms are what WordPress stores on insert and what every update writes back.
	 *
	 * @covers \Activitypub\get_stored_id_forms
	 */
	public function test_get_stored_id_forms() {
		$id      = 'https://example.com/uri-test/?a=1&b=2';
		$post_id = self::factory()->post->create( array( 'guid' => \esc_url_raw( $id ) ) );
		$forms   = get_stored_id_forms( $id );

		$this->assertSame( \get_post_field( 'guid', $post_id, 'raw' ), $forms[0], 'The first form is the stored insert form.' );

		\wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated',
			)
		);
		\clean_post_cache( $post_id );

		$this->assertSame( \get_post_field( 'guid', $post_id, 'raw' ), $forms[1], 'The second form is what an update writes back.' );
		$this->assertSame( $id, $forms[2], 'The third form is the raw ID, as meta values keep it.' );
		$this->assertSame( 'https://example.com/uri-test/?a=1&#38;b=2', $forms[3], 'The fourth form is what an update in wp-admin writes back since WordPress 7.2.' );
		$this->assertSame( \array_fill( 0, 4, 'https://example.com/plain' ), get_stored_id_forms( 'https://example.com/plain' ) );
	}

	/**
	 * An update in wp-admin writes back one of the forms, and unescaping it gives the ID back.
	 *
	 * In wp-admin, core also runs `wp_kses_data()` on the guid of every update. Since WordPress 7.2,
	 * whose `wp_kses()` parses with the HTML API, that writes `&#38;` and `&#39;`.
	 *
	 * @covers \Activitypub\get_stored_id_forms
	 * @covers \Activitypub\unescape_guid
	 * @dataProvider kses_parser_provider
	 *
	 * @param bool $legacy Whether `wp_kses()` uses its legacy parser rather than the HTML API (WordPress 7.2+).
	 */
	public function test_stored_id_forms_after_update_in_admin( $legacy ) {
		$parser = $legacy ? '__return_true' : '__return_false';
		\add_filter( 'wp_kses_force_legacy_parser', $parser, 20 );

		try {
			$id      = "https://example.com/uri-test/o'brien?a=1&b=2";
			$post_id = self::factory()->post->create( array( 'guid' => \esc_url_raw( $id ) ) );

			$this->with_admin_guid_filters(
				static function () use ( $post_id ) {
					\wp_update_post(
						array(
							'ID'         => $post_id,
							'post_title' => 'Updated in wp-admin',
						)
					);
				}
			);
		} finally {
			\remove_filter( 'wp_kses_force_legacy_parser', $parser, 20 );
		}

		\clean_post_cache( $post_id );
		$guid = \get_post_field( 'guid', $post_id, 'raw' );

		$this->assertContains( $guid, get_stored_id_forms( $id ), 'An update in wp-admin must write back one of the forms.' );
		$this->assertSame( $id, unescape_guid( $guid ), 'The form of an update in wp-admin must give the ID back.' );
	}

	/**
	 * The parsers `wp_kses()` can use. Before WordPress 7.2, both cases use the legacy parser.
	 *
	 * @return array<string, bool[]> Test cases: whether to force the legacy parser.
	 */
	public function kses_parser_provider() {
		return array(
			'legacy parser'   => array( true ),
			'HTML API parser' => array( false ),
		);
	}

	/**
	 * Test that an ID that is not a valid URL gets no hash.
	 *
	 * @covers \Activitypub\get_id_hash
	 * @dataProvider invalid_id_provider
	 *
	 * @param string $id The ID.
	 */
	public function test_get_id_hash_of_invalid_id( $id ) {
		$this->assertSame( '', get_id_hash( $id ) );
	}

	/**
	 * IDs that `esc_url_raw()` empties.
	 *
	 * @return array<string, string[]> Test cases.
	 */
	public function invalid_id_provider() {
		return array(
			'empty'          => array( '' ),
			'tag scheme'     => array( 'tag:example.com,2026:note-1' ),
			'did scheme'     => array( 'did:plc:abc123' ),
			'at scheme'      => array( 'at://did:plc:abc123/app.bsky.feed.post/1' ),
			'javascript url' => array( 'javascript:alert(1)' ),
		);
	}

	/**
	 * Unescaping a stored guid gives the ID back, after an insert and after an update.
	 *
	 * @covers \Activitypub\unescape_guid
	 */
	public function test_unescape_guid() {
		$id      = "https://example.com/uri-test/o'brien?a=1&b=2";
		$post_id = self::factory()->post->create( array( 'guid' => \esc_url_raw( $id ) ) );

		$this->assertSame( $id, unescape_guid( \get_post_field( 'guid', $post_id, 'raw' ) ), 'The insert form must give the ID back.' );

		\wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated',
			)
		);
		\clean_post_cache( $post_id );

		$this->assertSame( $id, unescape_guid( \get_post_field( 'guid', $post_id, 'raw' ) ), 'The update form must give the ID back.' );
		$this->assertSame( 'https://example.com/a&lt;b', unescape_guid( 'https://example.com/a&lt;b' ), 'Only the escapes core adds are reversed.' );
		$this->assertSame( 'https://example.com/a&#039;b', unescape_guid( 'https://example.com/a&amp;#039;b' ), 'Each escape is reversed once.' );
	}

	/**
	 * Test that only a readable date string after 1970 gives a timestamp.
	 *
	 * @covers \Activitypub\date_to_timestamp
	 */
	public function test_date_to_timestamp() {
		$this->assertSame( 1767225600, \Activitypub\date_to_timestamp( '2026-01-01T00:00:00Z' ) );
		$this->assertFalse( \Activitypub\date_to_timestamp( 'not a date' ) );
		$this->assertFalse( \Activitypub\date_to_timestamp( '0000-00-00T00:00:00Z' ) );
		$this->assertFalse( \Activitypub\date_to_timestamp( '1969-12-31T23:59:59Z' ) );
		$this->assertFalse( \Activitypub\date_to_timestamp( array( '2026-01-01T00:00:00Z' ) ) );
		$this->assertFalse( \Activitypub\date_to_timestamp( 1767225600 ) );
		$this->assertFalse( \Activitypub\date_to_timestamp( null ) );
	}

	/**
	 * Test that only a string is read as text.
	 *
	 * @covers \Activitypub\string_or_empty
	 */
	public function test_string_or_empty() {
		$this->assertSame( 'Text', \Activitypub\string_or_empty( 'Text' ) );
		$this->assertSame( '', \Activitypub\string_or_empty( array( 'Text' ) ) );
		$this->assertSame( '', \Activitypub\string_or_empty( 1 ) );
		$this->assertSame( '', \Activitypub\string_or_empty( null ) );
	}

	/**
	 * A URI, a Link and an object with nothing but its identity are references.
	 *
	 * @covers \Activitypub\is_reference
	 */
	public function test_is_reference() {
		$this->assertTrue( is_reference( 'https://remote.example/notes/1' ) );
		$this->assertTrue(
			is_reference(
				array(
					'type' => 'Link',
					'href' => 'https://remote.example/notes/1',
				)
			)
		);
		$this->assertTrue(
			is_reference(
				array(
					'id'   => 'https://remote.example/notes/1',
					'type' => 'Note',
				)
			)
		);
		$this->assertFalse(
			is_reference(
				array(
					'id'      => 'https://remote.example/notes/1',
					'type'    => 'Note',
					'content' => 'Hello',
				)
			)
		);
		$this->assertTrue(
			is_reference(
				array(
					'type' => 'Mention',
					'href' => 'https://remote.example/users/alice',
					'name' => '@alice',
				)
			)
		);
		$this->assertFalse( is_reference( 42 ) );
	}
}
