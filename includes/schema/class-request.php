<?php
/**
 * A consent request identifies the requesting actor’s instrument.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

use function Activitypub\is_same_host;

/**
 * A consent request identifies the requesting actor’s instrument.
 *
 * @since unreleased
 */
abstract class Request extends Activity {
	/**
	 * Describe the fields of this document.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema                             = parent::get_schema();
		$schema['required'][]               = 'instrument';
		$schema['properties']['instrument'] = Reference::SINGLE;
		return $schema;
	}

	/**
	 * The requesting actor can vouch for an instrument on its own host.
	 *
	 * @param array $document Normalized request.
	 * @return true|\WP_Error
	 */
	protected function validate( $document ) {
		if ( is_same_host( $document['actor'], $document['instrument'] ) ) {
			return true;
		}
		return new \WP_Error( 'rest_invalid_param', \__( 'The instrument must be on the actor’s host.', 'activitypub' ), array( 'status' => 400 ) );
	}
}
