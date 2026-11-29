<?php
/**
 * Example third-party activity schema used by the inbox and proxy tests.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Schema\Activity;

/**
 * An extension adds a required field, a business rule, and a storage transformation.
 */
class Reading_Offer_Schema extends Activity {
	/**
	 * Invocations in delivery order.
	 *
	 * @var string[]
	 */
	public static $calls = array();

	/**
	 * Require a label in addition to the usual activity fields.
	 *
	 * @return array
	 */
	public function get_schema() {
		self::$calls[]                 = 'select';
		$schema                        = parent::get_schema();
		$schema['required'][]          = 'label';
		$schema['properties']['label'] = array( 'type' => 'string' );
		return $schema;
	}

	/**
	 * Refuse a reserved label.
	 *
	 * @param array $document Normalized offer.
	 * @return bool
	 */
	protected function validate( $document ) {
		self::$calls[] = 'validate';
		return 'refuse' !== $document['label'];
	}

	/**
	 * Produce the representation stored by this extension.
	 *
	 * @param array $document Validated offer.
	 * @return array
	 */
	protected function sanitize( $document ) {
		self::$calls[]       = 'sanitize';
		$document['label']   = \strtolower( $document['label'] );
		$document['display'] = $document['label'];
		unset( $document['temporary'] );
		return $document;
	}
}
