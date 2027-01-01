<?php
/**
 * Activity schema.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

use function Activitypub\object_to_id;

/**
 * Shared rules for types that describe an activity.
 *
 * @since unreleased
 */
class Activity extends Base_Object {
	const TITLE = 'activity';

	/**
	 * Describe an activity with an actor and an object.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema                = parent::get_schema();
		$schema['required']    = array( 'id', 'type', 'actor', 'object' );
		$schema['properties'] += array(
			'actor'      => Reference::MULTIPLE,
			'object'     => Reference::MULTIPLE,
			'target'     => Reference::MULTIPLE,
			'origin'     => Reference::MULTIPLE,
			'instrument' => Reference::MULTIPLE,
		);
		return $schema;
	}

	/**
	 * Canonicalize the type before validation because it also names the dispatch hook.
	 *
	 * @param array $document Decoded activity.
	 * @return array|\WP_Error
	 */
	public function validate_and_sanitize( $document ) {
		// Everything after this, from the signature check to the handlers, reads the same single type.
		if ( \is_array( $document['type'] ?? null ) ) {
			$document['type'] = Factory::get_type( $document );
		}

		// The legacy inbox validators considered the literal string '0' an empty activity type.
		if ( '0' === ( $document['type'] ?? null ) ) {
			return new \WP_Error( 'rest_invalid_param', \__( 'The activity needs a valid type.', 'activitypub' ), array( 'status' => 400 ) );
		}
		if ( \is_string( $document['type'] ?? null ) ) {
			$document['type'] = \sanitize_html_class( $document['type'] );
		}
		return parent::validate_and_sanitize( $document );
	}

	/**
	 * Store the same actor identifier that signature verification checks.
	 *
	 * @param array $document Core-sanitized activity.
	 * @return array|\WP_Error
	 */
	protected function normalize( $document ) {
		if ( empty( $document['id'] ) ) {
			return new \WP_Error( 'rest_invalid_param', \__( 'The activity needs a valid id.', 'activitypub' ), array( 'status' => 400 ) );
		}
		$document['actor'] = object_to_id( $document['actor'] );
		if ( ! $document['actor'] ) {
			return new \WP_Error( 'activitypub_actor_without_id', \__( 'The activity actor has no id.', 'activitypub' ), array( 'status' => 400 ) );
		}
		return parent::normalize( $document );
	}
}
