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
final class Registry {
	private const TYPES = array(
		'accept'                => Accept::class,
		'reject'                => Reject::class,
		'create'                => Create::class,
		'undo'                  => Undo::class,
		'feature_request'       => Feature_Request::class,
		'quote_request'         => Quote_Request::class,
		'arrive'                => Intransitive_Activity::class,
		'travel'                => Intransitive_Activity::class,
		'question'              => Intransitive_Activity::class,
		'intransitive_activity' => Intransitive_Activity::class,
		'note'                  => Note::class,
		'link'                  => Link::class,
		'mention'               => Link::class,
	);

	/**
	 * Resolve a named type. Extensions register a schema class once for all consumers.
	 *
	 * @param string $type ActivityStreams type.
	 * @return Base_Object|null Null for an unregistered extension type.
	 */
	public static function get( $type ) {
		/**
		 * Filters schema classes keyed by the snake_case name of the ActivityStreams type.
		 *
		 * For example, register 'reading_offer' => Reading_Offer::class, where Reading_Offer
		 * extends Activity and declares its fields and storage rules.
		 *
		 * @param array $classes Type names mapped to Base_Object schema subclasses.
		 */
		$classes = \apply_filters( 'activitypub_schema_classes', self::TYPES );
		$key     = camel_to_snake_case( $type );
		if ( isset( $classes[ $key ] ) ) {
			$class = $classes[ $key ];
			return new $class();
		}

		if ( is_activity( $type ) || 'Activity' === $type ) {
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
		return null;
	}

	/**
	 * Prepare a decoded document for storage. A delivery must have an activity schema.
	 *
	 * @param mixed $document      A decoded ActivityStreams document.
	 * @param bool  $activity_only Whether the caller accepts only activities.
	 * @return array|\WP_Error
	 */
	public static function prepare( $document, $activity_only = false ) {
		if ( ! \is_array( $document ) ) {
			return new \WP_Error( 'rest_invalid_param', \__( 'Expected an ActivityStreams object.', 'activitypub' ), array( 'status' => 400 ) );
		}

		$type   = \is_string( $document['type'] ?? null ) ? \sanitize_html_class( $document['type'] ) : '';
		$schema = self::get( $type );
		if ( ! $schema ) {
			// Preserve unregistered activities on inbox hooks and unknown object types in the proxy.
			$schema = isset( $document['actor'], $document['object'] ) ? new Activity() : new Base_Object();
		}
		if ( $activity_only && ! $schema instanceof Activity ) {
			return new \WP_Error( 'rest_invalid_param', \__( 'The inbox accepts activities.', 'activitypub' ), array( 'status' => 400 ) );
		}
		return $schema->prepare( $document );
	}
}
