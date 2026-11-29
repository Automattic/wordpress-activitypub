<?php
/**
 * An intransitive activity can omit its object.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

/**
 * An intransitive activity can omit its object.
 *
 * @since unreleased
 */
class Intransitive_Activity extends Activity {
	/**
	 * Describe the fields of this document.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema             = parent::get_schema();
		$schema['required'] = array( 'id', 'type', 'actor' );
		return $schema;
	}
}
