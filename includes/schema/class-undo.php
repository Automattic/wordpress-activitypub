<?php
/**
 * Undo identifies the activity to reverse.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

/**
 * Undo identifies the activity to reverse.
 *
 * @since unreleased
 */
class Undo extends Activity {
	/**
	 * Describe the fields of this document.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema                   = parent::get_schema();
		$link                     = Reference::LINK;
		$link['required'][]       = 'id';
		$link['properties']['id'] = Reference::URI;

		$schema['properties']['object'] = array( 'anyOf' => array( Reference::URI, $link, Reference::OBJECT_ID ) );
		return $schema;
	}
}
