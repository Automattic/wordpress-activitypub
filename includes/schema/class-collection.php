<?php
/**
 * A collection or collection page containing objects or references.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

/**
 * A collection or collection page containing objects or references.
 *
 * @since unreleased
 */
class Collection extends Base_Object {
	const TITLE = 'collection';

	/**
	 * Describe the fields of this document.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema                = parent::get_schema();
		$schema['properties'] += array(
			'items'        => array( 'type' => 'array' ),
			'orderedItems' => array( 'type' => 'array' ),
			'totalItems'   => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
		);
		return $schema;
	}
}
