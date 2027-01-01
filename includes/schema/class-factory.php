<?php
/**
 * ActivityStreams schema lookup.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

use function Activitypub\camel_to_snake_case;
use function Activitypub\is_activity;
use function Activitypub\is_activity_object;
use function Activitypub\is_actor;
use function Activitypub\is_collection;

/**
 * Select the same schema for a document wherever it is received.
 *
 * @since unreleased
 */
final class Factory {
	/**
	 * Get the schema for a decoded ActivityStreams document.
	 *
	 * @param mixed $document Decoded document.
	 * @return Base_Object|\WP_Error
	 */
	public static function get_schema( $document ) {
		if ( \is_wp_error( $document ) ) {
			return $document;
		}
		if ( ! \is_array( $document ) ) {
			return new \WP_Error( 'rest_invalid_param', \__( 'Expected an ActivityStreams object.', 'activitypub' ), array( 'status' => 400 ) );
		}
		$type = \sanitize_html_class( self::get_type( $document ) );

		/**
		 * Filters the schema for an ActivityStreams document before the built-in lookup.
		 *
		 * @param Base_Object|null $schema   Schema instance, or null to use the default.
		 * @param array            $document Decoded document.
		 * @param string           $type     ActivityStreams type.
		 */
		$schema = \apply_filters( 'activitypub_schema', null, $document, $type );
		if ( null !== $schema ) {
			if ( ! $schema instanceof Base_Object ) {
				return new \WP_Error( 'activitypub_invalid_schema', \__( 'Invalid ActivityStreams schema.', 'activitypub' ) );
			}
			return $schema;
		}

		// The plugin autoloader resolves Schema\Quote_Request to class-quote-request.php.
		if ( \preg_match( '/^[A-Za-z][A-Za-z0-9_]*$/D', $type ) ) {
			$class = __NAMESPACE__ . '\\' . \ucwords( camel_to_snake_case( $type ), '_' );
			if ( \is_subclass_of( $class, Base_Object::class ) && ( new \ReflectionClass( $class ) )->isInstantiable() ) {
				return new $class();
			}
		}
		if ( is_activity( $type ) ) {
			return new Activity();
		}
		if ( is_actor( $type ) ) {
			return new Actor();
		}
		if ( is_collection( $type ) ) {
			return new Collection();
		}
		if ( is_activity_object( $type ) || 'Object' === $type ) {
			return new Base_Object();
		}

		// Unregistered activities can still be received by third-party inbox hooks.
		return isset( $document['actor'], $document['object'] ) ? new Activity() : new Base_Object();
	}

	/**
	 * Get the one type that decides how a document is handled.
	 *
	 * A document can have several types, for example `[ "Create", "Activity" ]`. The first activity type
	 * that says what happened wins over the generic ones and over types of extensions.
	 *
	 * @param array $document Decoded document.
	 * @return string The type, or an empty string if there is none.
	 */
	public static function get_type( $document ) {
		$types = $document['type'] ?? '';
		if ( ! \is_array( $types ) || ! \array_is_list( $types ) ) {
			return \is_string( $types ) ? $types : '';
		}

		$types = \array_filter( $types, 'is_string' );
		$types = \array_diff( $types, array( 'Activity', 'IntransitiveActivity' ) ) ?: $types;
		$known = \array_filter( $types, 'Activitypub\is_activity' );

		return (string) \current( $known ?: $types );
	}
}
