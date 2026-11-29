<?php
/**
 * A link or mention identifies its target by href.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

/**
 * A link or mention identifies its target by href.
 *
 * @since unreleased
 */
class Link extends Base_Object {
	const TITLE = 'link';

	/**
	 * Describe the fields of this document.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema                       = parent::get_schema();
		$schema['required']           = array( 'href' );
		$schema['properties']['href'] = Reference::URI;
		return $schema;
	}
}
