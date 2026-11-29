<?php
/**
 * Incoming ActivityStreams documents.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Rest;

use Activitypub\Rest\Inbox_Activity;

/**
 * Document-level validation and normalization.
 *
 * @coversDefaultClass \Activitypub\Rest\Inbox_Activity
 */
class Test_Inbox_Activity extends \WP_UnitTestCase {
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
		$result    = Inbox_Activity::prepare( $document );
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
