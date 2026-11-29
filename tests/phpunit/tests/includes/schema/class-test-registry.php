<?php
/**
 * Incoming ActivityStreams documents.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Schema;

use Activitypub\Schema\Registry;

/**
 * Document-level validation and normalization.
 *
 * @coversDefaultClass \Activitypub\Schema\Registry
 */
class Test_Schema_Registry extends \WP_UnitTestCase {
	/**
	 * A valid non-activity can be prepared for storage without inbox-only fields.
	 *
	 * @dataProvider remote_objects
	 *
	 * @param array $document Fetched ActivityStreams object.
	 * @param array $expected Fields in its storage representation.
	 */
	public function test_remote_object_storage( $document, $expected ) {
		$result = Registry::prepare( $document );
		$this->assertNotWPError( $result );
		$this->assertSame( $expected, \array_intersect_key( $result, $expected ) );
		$this->assertWPError( Registry::prepare( $document, true ) );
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
	 * The same Create rule and normalized result apply to delivery and ordinary storage.
	 */
	public function test_create_has_one_storage_representation() {
		$document = array(
			'id'     => 'https://remote.example/create',
			'type'   => 'Create',
			'actor'  => array( 'id' => 'https://remote.example/alice' ),
			'object' => array(
				'id'         => 'https://remote.example/note',
				'type'       => 'Note',
				'contentMap' => array( 'en' => 'Hello' ),
			),
		);
		$stored   = Registry::prepare( $document );
		$this->assertNotWPError( $stored );
		$this->assertSame( $document['actor']['id'], $stored['actor'] );
		$this->assertSame( 'Hello', $stored['object']['content'] );
		$this->assertSame( $stored, Registry::prepare( $document, true ) );

		unset( $document['object']['contentMap'] );
		$this->assertWPError( Registry::prepare( $document ) );
		$this->assertWPError( Registry::prepare( $document, true ) );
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
		$result    = Registry::prepare( $document, true );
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
