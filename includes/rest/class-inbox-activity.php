<?php
/**
 * Incoming ActivityStreams documents.
 *
 * @package Activitypub
 */

namespace Activitypub\Rest;

use Activitypub\Schema\Registry;

/**
 * Apply document validation to inbox REST requests.
 *
 * @since unreleased
 */
class Inbox_Activity {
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
		 * @deprecated unreleased Use activitypub_schema_classes.
		 *
		 * @param bool|\WP_Error   $valid   Validation result.
		 * @param mixed            $value  Object from the incoming activity.
		 * @param \WP_REST_Request $request Inbox request.
		 * @param string           $key     Argument name.
		 */
		return \apply_filters_deprecated( 'activitypub_validate_object', array( true, $value, $request, $key ), 'unreleased', 'activitypub_schema_classes' );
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
		$activity = Registry::prepare( $document, true );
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
}
