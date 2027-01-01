<?php
/**
 * Incoming ActivityStreams documents.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Schema;

use Activitypub\Schema\Activity;
use Activitypub\Schema\Base_Object;
use Activitypub\Schema\Create;
use Activitypub\Schema\Factory;
use Activitypub\Schema\Mention;
use Activitypub\Schema\Question;
use Activitypub\Schema\Quote_Request;

/**
 * Document-level validation and normalization.
 *
 * @coversDefaultClass \Activitypub\Schema\Factory
 */
class Test_Schema_Factory extends \WP_UnitTestCase {
	/**
	 * Compound type names and types that inherit all their fields resolve by name.
	 */
	public function test_resolves_schema_classes_by_name() {
		$this->assertInstanceOf( Quote_Request::class, Factory::get_schema( array( 'type' => 'QuoteRequest' ) ) );
		$this->assertInstanceOf( Quote_Request::class, Factory::get_schema( array( 'type' => 'quote_request' ) ) );
		$this->assertInstanceOf( Question::class, Factory::get_schema( array( 'type' => 'Question' ) ) );
		$this->assertInstanceOf( Mention::class, Factory::get_schema( array( 'type' => 'Mention' ) ) );
	}

	/**
	 * A valid non-activity can be prepared for storage without inbox-only fields.
	 *
	 * @dataProvider remote_objects
	 *
	 * @param array $document Fetched ActivityStreams object.
	 * @param array $expected Fields in its storage representation.
	 */
	public function test_remote_object_storage( $document, $expected ) {
		$schema = Factory::get_schema( $document );
		$this->assertInstanceOf( Base_Object::class, $schema );
		$this->assertNotInstanceOf( Activity::class, $schema );
		$result = $schema->validate_and_sanitize( $document );
		$this->assertNotWPError( $result );
		$this->assertSame( $expected, \array_intersect_key( $result, $expected ) );
	}

	/**
	 * Unknown types use the generic object or activity schema.
	 */
	public function test_unknown_document_types() {
		$document = array( 'type' => 'CustomObject' );
		$this->assertSame( Base_Object::class, \get_class( Factory::get_schema( $document ) ) );
		$this->assertSame( Base_Object::class, \get_class( Factory::get_schema( array( 'type' => 'Answer' ) ) ) );
		$this->assertSame( Base_Object::class, \get_class( Factory::get_schema( array( 'type' => 'Factory' ) ) ) );

		$document['actor']  = 'https://remote.example/alice';
		$document['object'] = 'https://remote.example/book';
		$this->assertInstanceOf( Activity::class, Factory::get_schema( $document ) );
	}

	/**
	 * Representative non-activity documents that the proxy retrieves.
	 *
	 * @return array
	 */
	public function remote_objects() {
		$id = 'https://remote.example/object';
		return array(
			'actor'           => array(
				array(
					'type'              => 'Person',
					'id'                => $id,
					'preferredUsername' => 'alice',
					'inbox'             => $id . '/inbox',
				),
				array( 'preferredUsername' => 'alice' ),
			),
			'note'            => array(
				array(
					'type'       => 'Note',
					'id'         => $id,
					'contentMap' => array( 'en' => 'Hello' ),
					'to'         => 'as:Public',
				),
				array(
					'to'      => array( 'as:Public' ),
					'content' => 'Hello',
				),
			),
			'collection page' => array(
				array(
					'type'         => 'OrderedCollectionPage',
					'orderedItems' => array( $id ),
					'totalItems'   => '1',
				),
				array(
					'orderedItems' => array( $id ),
					'totalItems'   => 1,
				),
			),
			'link'            => array(
				array(
					'type' => 'Link',
					'href' => $id,
				),
				array( 'href' => $id ),
			),
		);
	}

	/**
	 * A selected Create schema validates and sanitizes its document.
	 */
	public function test_create_has_one_storage_representation() {
		$document = array(
			'id'     => 'https://remote.example/create',
			'type'   => 'Create',
			'actor'  => array(
				'id'   => 'https://remote.example/alice',
				'type' => array( 'Person', 'vcard:Individual' ),
			),
			'object' => array(
				'id'         => 'https://remote.example/note',
				'type'       => array( 'Note', 'prov:Entity' ),
				'contentMap' => array( 'en' => 'Hello' ),
			),
		);
		$schema   = Factory::get_schema( $document );
		$this->assertInstanceOf( Create::class, $schema );
		$stored = $schema->validate_and_sanitize( $document );
		$this->assertNotWPError( $stored );
		$this->assertSame( $document['actor']['id'], $stored['actor'] );
		$this->assertSame( 'Hello', $stored['object']['content'] );
		$this->assertSame( $document['object']['type'], $stored['object']['type'] );

		unset( $document['object']['contentMap'] );
		$this->assertWPError( $schema->validate_and_sanitize( $document ) );
	}

	/**
	 * An activity with several types is handled as the one that says what happened.
	 *
	 * @dataProvider type_lists
	 *
	 * @covers ::get_type
	 *
	 * @param array  $types    The types of the activity.
	 * @param string $expected The type it is handled as.
	 */
	public function test_type_lists( $types, $expected ) {
		$document = array(
			'id'     => 'https://remote.example/activity',
			'type'   => $types,
			'actor'  => 'https://remote.example/actor',
			'object' => array(
				'id'      => 'https://remote.example/note',
				'type'    => 'Note',
				'content' => 'Hello',
			),
		);

		$schema = Factory::get_schema( $document );
		$this->assertInstanceOf( Activity::class, $schema );
		$this->assertSame( 'Create' === $expected, $schema instanceof Create );

		$result = $schema->validate_and_sanitize( $document );
		$this->assertNotWPError( $result );
		$this->assertSame( $expected, $result['type'] );
	}

	/**
	 * Activities with several types.
	 *
	 * @return array[]
	 */
	public function type_lists() {
		return array(
			'generic type last'   => array( array( 'Create', 'Activity' ), 'Create' ),
			'generic type first'  => array( array( 'Activity', 'Create' ), 'Create' ),
			'extension type last' => array( array( 'Like', 'LikeAction' ), 'Like' ),
			'extension first'     => array( array( 'LikeAction', 'Like' ), 'Like' ),
			'unregistered type'   => array( array( 'ReadingOffer', 'Activity' ), 'ReadingOffer' ),
			'one type'            => array( array( 'Create' ), 'Create' ),
		);
	}

	/**
	 * Apply the matching activity type’s requirements.
	 *
	 * @dataProvider activity_documents
	 *
	 * @param array $document Activity fields.
	 * @param bool  $valid    Whether it should be accepted.
	 */
	public function test_document_rules( $document, $valid ) {
		$document += array(
			'id'    => 'https://remote.example/activity',
			'actor' => 'https://remote.example/actor',
		);
		$schema    = Factory::get_schema( $document );
		$this->assertInstanceOf( Activity::class, $schema );
		$result = $schema->validate_and_sanitize( $document );
		if ( $valid ) {
			$this->assertNotWPError( $result );
		} else {
			$this->assertWPError( $result );
			$this->assertSame( 400, $result->get_error_data()['status'] );
		}
	}

	/**
	 * Example activities for each structural and cross-field rule.
	 *
	 * @return array Documents with type-dependent requirements.
	 */
	public function activity_documents() {
		$id = 'https://remote.example/object';
		return array(
			'zero activity type'           => array(
				array(
					'type'   => '0',
					'object' => $id,
				),
				false,
			),
			'empty type list'              => array(
				array(
					'type'   => array(),
					'object' => $id,
				),
				false,
			),
			'type list without text'       => array(
				array(
					'type'   => array( array( 'Like' ) ),
					'object' => $id,
				),
				false,
			),
			'Create in a type list'        => array(
				array(
					'type'   => array( 'Activity', 'Create' ),
					'object' => $id,
				),
				false,
			),
			'Arrive without object'        => array( array( 'type' => 'Arrive' ), true ),
			'Follow without object'        => array( array( 'type' => 'Follow' ), false ),
			'Undo reference'               => array(
				array(
					'type'   => 'Undo',
					'object' => $id,
				),
				true,
			),
			'Flag list'                    => array(
				array(
					'type'   => 'Flag',
					'object' => array( $id, $id ),
				),
				true,
			),
			'Create after type sanitation' => array(
				array(
					'type'   => 'Cr!eate',
					'object' => $id,
				),
				false,
			),
			'Accept of a URI'              => array(
				array(
					'type'   => 'Accept',
					'object' => $id,
				),
				false,
			),
			'Reject of incomplete Follow'  => array(
				array(
					'type'   => 'Reject',
					'object' => array( 'id' => $id ),
				),
				false,
			),
			'URL alone is not an identity' => array(
				array(
					'type'   => 'Follow',
					'object' => array( 'url' => $id ),
				),
				false,
			),
			'Link requires href'           => array(
				array(
					'type'   => 'Like',
					'object' => array(
						'id'   => $id,
						'type' => 'Link',
					),
				),
				false,
			),
			'empty audience'               => array(
				array(
					'type'   => 'Like',
					'object' => $id,
					'to'     => array(),
				),
				true,
			),
			'explicit null audience'       => array(
				array(
					'type'   => 'Like',
					'object' => $id,
					'to'     => null,
				),
				false,
			),
			'foreign instrument'           => array(
				array(
					'type'       => 'FeatureRequest',
					'object'     => $id,
					'instrument' => 'https://other.example/featured',
				),
				false,
			),
			'missing instrument'           => array(
				array(
					'type'   => 'QuoteRequest',
					'object' => $id,
				),
				false,
			),
		);
	}
}
