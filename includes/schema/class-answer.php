<?php
/**
 * An answer identifies the activity being accepted or rejected.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

/**
 * An answer identifies the activity being accepted or rejected.
 *
 * @since unreleased
 */
abstract class Answer extends Activity {
	/**
	 * Describe the fields of this document.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema                         = parent::get_schema();
		$schema['properties']['object'] = array(
			'type'       => 'object',
			'required'   => array( 'id', 'type', 'actor', 'object' ),
			'properties' => array(
				'id'     => Reference::URI,
				'type'   => array( 'type' => 'string' ),
				'actor'  => Reference::SINGLE,
				'object' => Reference::MULTIPLE,
			),
		);
		return $schema;
	}
}
