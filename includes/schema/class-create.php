<?php
/**
 * A Create carries an identified object with content the site can store.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

use Activitypub\Collection\Interactions;

use function Activitypub\is_activity_reply;
use function Activitypub\is_quote_activity;

/**
 * A Create carries an identified object with content the site can store.
 *
 * @since unreleased
 */
class Create extends Activity {
	/**
	 * Describe the fields of this document.
	 *
	 * @return array
	 */
	public function get_schema() {
		$schema                         = parent::get_schema();
		$schema['properties']['object'] = Reference::IDENTIFIED;
		return $schema;
	}

	/**
	 * An image-only reply or quote is valid when the site's importer can use its image.
	 *
	 * @param array $document Normalized Create.
	 * @return true|\WP_Error
	 */
	protected function validate( $document ) {
		if ( \is_string( $document['object']['content'] ?? null ) ||
			( ( is_activity_reply( $document ) || is_quote_activity( $document ) ) && Interactions::get_image_attachments( $document['object'], false ) )
		) {
			return true;
		}
		return new \WP_Error( 'rest_invalid_param', \__( 'The object of a Create needs content.', 'activitypub' ), array( 'status' => 400 ) );
	}
}
