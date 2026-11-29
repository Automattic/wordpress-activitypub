<?php
/**
 * Shared REST callbacks for inbox deliveries.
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
trait Inbox_Request {
	/**
	 * Describe the POST endpoint shared by the actor inbox and the shared inbox.
	 *
	 * @param array $args Additional route arguments, such as the receiving actor's user_id.
	 * @return array REST endpoint definition.
	 */
	protected function get_inbox_post_endpoint( $args = array() ) {
		$args['object'] = array( 'validate_callback' => array( $this, 'validate_legacy_object' ) );

		return array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'create_item' ),
			'permission_callback' => array( $this, 'verify_signature' ),
			'validate_callback'   => array( $this, 'validate_inbox_request' ),
			'args'                => $args,
		);
	}


	/**
	 * Let existing integrations veto an inbox object through the original REST argument.
	 *
	 * @param mixed            $value  The original object.
	 * @param \WP_REST_Request $request The inbox request.
	 * @param string           $key     Argument name.
	 * @return bool|\WP_Error
	 */
	public function validate_legacy_object( $value, $request, $key ) {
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
	public function validate_inbox_request( $request ) {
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
