<?php
/**
 * Incoming ActivityStreams documents.
 *
 * @package Activitypub
 */

namespace Activitypub\Rest;

use Activitypub\Collection\Interactions;

use function Activitypub\camel_to_snake_case;
use function Activitypub\is_activity_reply;
use function Activitypub\is_quote_activity;
use function Activitypub\is_same_host;
use function Activitypub\object_to_id;

/**
 * Select and apply the rules for one delivered or relayed activity.
 *
 * @since unreleased
 */
class Inbox_Activity {
	use Language_Map;

	/**
	 * Addressing properties can each contain one recipient or a list.
	 */
	private const AUDIENCE = array( 'to', 'cc', 'bto', 'bcc', 'audience' );

	/**
	 * The schema used by WordPress for the JSON document. Extensions may supply
	 * a document-wide check or sanitizer alongside their schema properties.
	 *
	 * @param string $type Activity type.
	 * @return array The activity schema.
	 */
	public static function get_schema( $type = '' ) {
		$uri = array(
			'type'    => 'string',
			'format'  => 'uri',
			'pattern' => '^[Hh][Tt][Tt][Pp][Ss]?://[^/?#\s]+',
		);

		$identified = array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array(
				'id'   => $uri,
				'type' => array( 'type' => 'string' ),
			),
		);
		$object     = $identified;
		// A Link or Mention is identified by href even when it also carries an id.
		$object['properties']['type']['pattern'] = '^(?!(?:Link|Mention)$)';

		$link       = array(
			'type'       => 'object',
			'required'   => array( 'type', 'href' ),
			'properties' => array(
				'type' => array(
					'type' => 'string',
					'enum' => array( 'Link', 'Mention' ),
				),
				'href' => $uri,
			),
		);
		$reference  = array( 'anyOf' => array( $uri, $link, $object ) );
		$list       = array(
			'type'     => 'array',
			'minItems' => 1,
			'items'    => $reference,
		);
		$references = array( 'anyOf' => array( $uri, $link, $object, $list ) );

		$schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'activity',
			'type'       => 'object',
			'required'   => array( 'id', 'type', 'actor', 'object' ),
			'properties' => array(
				'id'         => $uri,
				'type'       => array(
					'type'      => 'string',
					'minLength' => 1,
				),
				'actor'      => $references,
				'object'     => $references,
				'target'     => $references,
				'origin'     => $references,
				'instrument' => $references,
			),
		);

		// Preserve the compact Public identifiers understood by the recipient and visibility helpers.
		$public    = array(
			'type' => 'string',
			'enum' => ACTIVITYPUB_PUBLIC_AUDIENCE_IDENTIFIERS,
		);
		$recipient = array( 'anyOf' => array( $uri, $public, $link, $object ) );
		foreach ( self::AUDIENCE as $field ) {
			$schema['properties'][ $field ] = array(
				'type'  => 'array',
				'items' => $recipient,
			);
		}

		// Use the same type name as the receiving handler, including for extension types.
		switch ( camel_to_snake_case( $type ) ) {
			case 'arrive':
			case 'travel':
			case 'question':
			case 'intransitive_activity':
				$schema['required'] = array( 'id', 'type', 'actor' );
				break;

			case 'create':
				$schema['properties']['object'] = $identified;
				$schema['validate_callback']    = array( self::class, 'validate_create' );
				break;

			case 'accept':
			case 'reject':
				$schema['properties']['object'] = array(
					'type'       => 'object',
					'required'   => array( 'id', 'type', 'actor', 'object' ),
					'properties' => array(
						'id'     => $uri,
						'type'   => array( 'type' => 'string' ),
						'actor'  => $reference,
						'object' => $references,
					),
				);
				break;

			case 'undo':
				// Undo handlers look up the embedded activity by its id.
				$undo_link                      = $link;
				$undo_link['required'][]        = 'id';
				$undo_link['properties']['id']  = $uri;
				$schema['properties']['object'] = array( 'anyOf' => array( $uri, $undo_link, $object ) );
				break;

			case 'quote_request':
			case 'feature_request':
				$schema['required'][]               = 'instrument';
				$schema['properties']['instrument'] = $reference;
				$schema['validate_callback']        = array( self::class, 'validate_instrument' );
				break;
		}

		/**
		 * Filters the schema for one incoming activity type.
		 *
		 * @param array  $schema JSON Schema. Optional validate_callback and sanitize_callback
		 *                       receive the whole normalized document. A validator returns true
		 *                       or WP_Error, a sanitizer the activity or WP_Error.
		 * @param string $type   The activity type.
		 */
		return \apply_filters( 'activitypub_rest_activity_schema', $schema, $type );
	}

	/**
	 * Let existing integrations veto an inbox object through the original REST argument.
	 *
	 * @param mixed            $value  The original object.
	 * @param \WP_REST_Request $request The inbox request.
	 * @param string           $key     Argument name.
	 * @return bool|\WP_Error
	 */
	public static function validate_legacy_object( $value, $request, $key ) {
		/**
		 * Filters the ActivityPub object validation.
		 *
		 * @deprecated unreleased Use activitypub_rest_activity_schema.
		 *
		 * @param bool|\WP_Error   $valid   Validation result.
		 * @param mixed            $value  Object from the incoming activity.
		 * @param \WP_REST_Request $request Inbox request.
		 * @param string           $key     Argument name.
		 */
		return \apply_filters_deprecated( 'activitypub_validate_object', array( true, $value, $request, $key ), 'unreleased', 'activitypub_rest_activity_schema' );
	}

	/**
	 * Prepare the activity before signature verification. The signature digest
	 * still uses the original bytes from WP_REST_Request::get_body().
	 *
	 * @param \WP_REST_Request $request The inbox request.
	 * @return true|\WP_Error
	 */
	public static function validate_request( $request ) {
		$document = $request->get_json_params();
		$activity = self::prepare( $document );
		if ( \is_wp_error( $activity ) ) {
			return $activity;
		}

		// The actor inbox's user_id identifies the receiving route and belongs exclusively to the path.
		$route = $request->get_url_params();
		if ( \array_intersect_key( $route, $document ) || \array_intersect_key( $route, $activity ) ) {
			return new \WP_Error( 'rest_invalid_param', \__( 'An activity cannot supply an inbox route parameter.', 'activitypub' ), array( 'status' => 400 ) );
		}

		foreach ( \array_keys( \array_diff_key( $document, $activity ) ) as $field ) {
			unset( $request[ $field ] );
		}
		foreach ( $activity as $field => $value ) {
			if ( ! \array_key_exists( $field, $document ) ) {
				// set_param() updates existing buckets. A new activity property belongs in JSON.
				unset( $request[ $field ] );
			} elseif ( $document[ $field ] === $value ) {
				continue;
			}
			$request->set_param( $field, $value );
		}

		return true;
	}

	/**
	 * Apply the same schema to a JSON body or an activity fetched from its origin.
	 *
	 * @param mixed $activity Decoded ActivityStreams document.
	 * @return array|\WP_Error Prepared activity or the first validation error.
	 */
	public static function prepare( $activity ) {
		if ( ! \is_array( $activity ) ) {
			return new \WP_Error( 'rest_invalid_param', \__( 'Expected an activity in the JSON body.', 'activitypub' ), array( 'status' => 400 ) );
		}

		if ( isset( $activity['type'] ) && \is_string( $activity['type'] ) ) {
			$activity['type'] = \sanitize_html_class( $activity['type'] );
		}
		foreach ( self::AUDIENCE as $field ) {
			if ( \array_key_exists( $field, $activity ) && ! ( \is_array( $activity[ $field ] ) && \array_is_list( $activity[ $field ] ) ) ) {
				$activity[ $field ] = array( $activity[ $field ] );
			}
		}

		$type   = \is_string( $activity['type'] ?? null ) ? $activity['type'] : '';
		$schema = self::get_schema( $type );

		$valid = \rest_validate_value_from_schema( $activity, $schema, 'activity' );
		if ( \is_wp_error( $valid ) ) {
			// Retain the REST missing-argument response for a missing top-level property.
			$missing = \array_diff( $schema['required'] ?? array(), \array_keys( $activity ) );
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

		$activity = \rest_sanitize_value_from_schema( $activity, $schema, 'activity' );
		if ( \is_wp_error( $activity ) ) {
			return $activity;
		}

		if ( empty( $activity['id'] ) ) {
			return new \WP_Error( 'rest_invalid_param', \__( 'The activity needs a valid id.', 'activitypub' ), array( 'status' => 400 ) );
		}
		$activity['actor'] = object_to_id( $activity['actor'] );
		if ( ! $activity['actor'] ) {
			return new \WP_Error( 'activitypub_actor_without_id', \__( 'The activity actor has no id.', 'activitypub' ), array( 'status' => 400 ) );
		}
		if ( isset( $activity['object'] ) ) {
			$activity['object'] = ( new self() )->localize_language_maps( $activity['object'] );
		}

		if ( isset( $schema['validate_callback'] ) ) {
			$valid = \call_user_func( $schema['validate_callback'], $activity );
			if ( false === $valid ) {
				return new \WP_Error( 'rest_invalid_param', \__( 'Invalid activity.', 'activitypub' ), array( 'status' => 400 ) );
			}
			if ( \is_wp_error( $valid ) ) {
				return $valid;
			}
		}

		return isset( $schema['sanitize_callback'] ) ? \call_user_func( $schema['sanitize_callback'], $activity ) : $activity;
	}

	/**
	 * A Create needs text or an image the site's reply/quote importer can use.
	 *
	 * @param array $activity Activity with localized text.
	 * @return true|\WP_Error
	 */
	public static function validate_create( $activity ) {
		if ( \is_string( $activity['object']['content'] ?? null ) ||
			( ( is_activity_reply( $activity ) || is_quote_activity( $activity ) ) && Interactions::get_image_attachments( $activity['object'], false ) )
		) {
			return true;
		}

		return new \WP_Error( 'rest_invalid_param', \__( 'The object of a Create needs content.', 'activitypub' ), array( 'status' => 400 ) );
	}

	/**
	 * Only the requesting actor's server can supply its instrument.
	 *
	 * @param array $activity Activity with identified actor and instrument.
	 * @return true|\WP_Error
	 */
	public static function validate_instrument( $activity ) {
		if ( is_same_host( $activity['actor'], $activity['instrument'] ) ) {
			return true;
		}

		return new \WP_Error( 'rest_invalid_param', \__( 'The instrument must be on the actor’s host.', 'activitypub' ), array( 'status' => 400 ) );
	}
}
