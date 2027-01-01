<?php
/**
 * An actor profile and its delivery endpoints.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

/**
 * An actor profile and its delivery endpoints.
 *
 * @since unreleased
 */
class Actor extends Base_Object {
	const TITLE = 'actor';

	/**
	 * Describe the fields of this document.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema                = parent::get_schema();
		$schema['required']    = array( 'id', 'type' );
		$schema['properties'] += array(
			'inbox'             => Reference::SINGLE,
			'outbox'            => Reference::SINGLE,
			'preferredUsername' => array( 'type' => 'string' ),
		);
		return $schema;
	}
}
