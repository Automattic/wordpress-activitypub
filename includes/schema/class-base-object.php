<?php
/**
 * Schema for stored ActivityStreams objects.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

use Activitypub\Rest\Language_Map;

/**
 * Subclasses describe their fields in get_schema(). WordPress applies that schema
 * to the document. validate() and sanitize() can express additional type-specific rules.
 *
 * @since unreleased
 */
class Base_Object {
	use Language_Map;

	const TITLE = 'object';

	private const AUDIENCE = array( 'to', 'cc', 'bto', 'bcc', 'audience' );

	/**
	 * Describe the fields common to ActivityStreams objects.
	 *
	 * @return array JSON Schema for the document.
	 */
	public function get_schema() {
		$properties = array(
			'id'   => Reference::URI,
			'type' => array(
				'type'      => 'string',
				'minLength' => 1,
			),
		);
		foreach ( self::AUDIENCE as $field ) {
			$properties[ $field ] = array(
				'type'  => 'array',
				'items' => Reference::RECIPIENT,
			);
		}

		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => static::TITLE,
			'type'       => 'object',
			'properties' => $properties,
		);
	}

	/**
	 * Prepare one document for storage, regardless of how it arrived.
	 *
	 * @param array $document Decoded document.
	 * @return array|\WP_Error
	 */
	public function validate_and_sanitize( $document ) {
		foreach ( self::AUDIENCE as $key ) {
			if ( \array_key_exists( $key, $document ) && ! ( \is_array( $document[ $key ] ) && \array_is_list( $document[ $key ] ) ) ) {
				$document[ $key ] = array( $document[ $key ] );
			}
		}

		$schema = $this->get_schema();
		$valid  = \rest_validate_value_from_schema( $document, $schema, static::TITLE );
		if ( \is_wp_error( $valid ) ) {
			$missing = \array_diff( $schema['required'] ?? array(), \array_keys( $document ) );
			if ( $missing ) {
				return new \WP_Error(
					'rest_missing_callback_param',
					$valid->get_error_message(),
					array(
						'status' => 400,
						'params' => \array_values( $missing ),
					)
				);
			}
			return new \WP_Error( 'rest_invalid_param', $valid->get_error_message(), array( 'status' => 400 ) );
		}

		$document = \rest_sanitize_value_from_schema( $document, $schema, static::TITLE );
		if ( \is_wp_error( $document ) ) {
			return $document;
		}

		$document = $this->normalize( $document );
		if ( \is_wp_error( $document ) ) {
			return $document;
		}

		$valid = $this->validate( $document );
		if ( \is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( true !== $valid ) {
			return new \WP_Error( 'rest_invalid_param', \__( 'Invalid document.', 'activitypub' ), array( 'status' => 400 ) );
		}

		return $this->sanitize( $document );
	}

	/**
	 * Resolve natural-language values to the site language before checking storage rules.
	 *
	 * @param array $document Decoded document.
	 * @return array|\WP_Error
	 */
	protected function normalize( $document ) {
		return $this->localize_language_maps( $document );
	}

	/**
	 * Check relationships between normalized fields that JSON Schema cannot express.
	 *
	 * @param array $document Normalized document.
	 * @return bool|\WP_Error
	 */
	protected function validate( $document ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		return true;
	}

	/**
	 * Apply a type-specific transformation before storage.
	 *
	 * @param array $document Validated document.
	 * @return array|\WP_Error
	 */
	protected function sanitize( $document ) {
		return $document;
	}
}
