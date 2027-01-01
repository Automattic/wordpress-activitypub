<?php
/**
 * Note schema.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

/**
 * A standalone Note may have text, a language map, or an attachment.
 *
 * @since unreleased
 */
class Note extends Base_Object {
	const TITLE = 'note';

	/**
	 * Describe a Note's author and content.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema                = parent::get_schema();
		$schema['properties'] += array(
			'attributedTo' => Reference::MULTIPLE,
			'content'      => array( 'type' => 'string' ),
			'contentMap'   => array(
				'type'                 => 'object',
				'additionalProperties' => array( 'type' => 'string' ),
			),
		);
		return $schema;
	}
}
