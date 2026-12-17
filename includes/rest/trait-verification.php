<?php
/**
 * Verification Trait file.
 *
 * @package Activitypub
 */

namespace Activitypub\Rest;

use Activitypub\Collection\Actors;
use Activitypub\OAuth\Scope;
use Activitypub\OAuth\Server as OAuth_Server;
use Activitypub\Signature;

use function Activitypub\is_same_host;
use function Activitypub\object_to_id;
use function Activitypub\use_authorized_fetch;
use function Activitypub\user_can_act_as_blog;

/**
 * Verification Trait.
 *
 * Provides methods for verifying HTTP Signatures (S2S) and OAuth (C2S).
 * Controllers can use this trait for permission callbacks.
 */
trait Verification {
	/**
	 * Verify HTTP Signature for server-to-server requests.
	 *
	 * Verifies the signature of POST, PUT, PATCH, and DELETE requests,
	 * as well as GET requests when authorized fetch is enabled.
	 * HEAD requests are bypassed by default so caches and link-checkers
	 * can probe public endpoints; callers that pass `$force_signature`
	 * (e.g. FEP-8fcf's `/followers/sync`) require signatures on HEAD too.
	 *
	 * @see https://www.w3.org/wiki/SocialCG/ActivityPub/Primer/Authentication_Authorization#Authorized_fetch
	 * @see https://swicg.github.io/activitypub-http-signature/#authorized-fetch
	 *
	 * @param \WP_REST_Request $request         The request object.
	 * @param bool             $force_signature Optional. When true, GET and HEAD requests also
	 *                                          require a valid signature even with Authorized
	 *                                          Fetch disabled. Use for endpoints that are
	 *                                          peer-only (e.g. FEP-8fcf's `/followers/sync`).
	 *                                          Default false.
	 * @return bool|\WP_Error True if authorized, WP_Error otherwise.
	 */
	public function verify_signature( $request, $force_signature = false ) {
		/*
		 * The HEAD short-circuit exists so caches and link-checkers can probe public endpoints
		 * without a signature. A seek request carries an `item` and answers with a Location that a
		 * bare probe does not, so it must not ride the bypass; it is answered like the GET of the
		 * same URL instead, which is where its Location comes from.
		 */
		if ( 'HEAD' === $request->get_method() && ! $force_signature && null === $request->get_param( 'item' ) ) {
			return true;
		}

		/*
		 * A delivery has to name its sender: the key binding below compares the signer with the
		 * actor. Core sanitizes the body before this runs, so an actor without an id arrives here
		 * as nothing. Only reads (an authorized-fetch GET) come without a body.
		 */
		if (
			! \in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) &&
			! object_to_id( $request->get_json_params()['actor'] ?? null )
		) {
			return new \WP_Error(
				'activitypub_actor_without_id',
				\__( 'The activity actor has no id.', 'activitypub' ),
				array( 'status' => 400 )
			);
		}

		/*
		 * Runs before the deferral and before any key work: it costs a URL parse, while everything
		 * below it can go to the network, either to fetch the signing key or, on the deferred
		 * Delete path, to check the named object for a tombstone.
		 */
		$activity_id_check = $this->verify_activity_id( $request );
		if ( \is_wp_error( $activity_id_check ) ) {
			return $activity_id_check;
		}

		/**
		 * Filter to defer signature verification.
		 *
		 * Skip signature verification for debugging purposes or to reduce load for
		 * certain Activity-Types, like "Delete". Callers that want to preserve
		 * mandatory signing for endpoints passing `$force_signature = true`
		 * (e.g. FEP-8fcf's `/followers/sync`) should inspect the third argument
		 * and return `false` in that case.
		 *
		 * @param bool             $defer           Whether to defer signature verification.
		 * @param \WP_REST_Request $request         The request used to generate the response.
		 * @param bool             $force_signature Whether the caller has forced signature
		 *                                          verification for this endpoint.
		 * @return bool Whether to defer signature verification.
		 */
		$defer = \apply_filters( 'activitypub_defer_signature_verification', false, $request, $force_signature );

		if ( $defer ) {
			return true;
		}

		/*
		 * POSTs always have to be signed. Reads only require a signature in secure mode or when
		 * forced: a HEAD reaching this point is a seek, and its Location is the one a GET of the same
		 * URL hands out, so the two must be answered alike.
		 */
		if ( ! \in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) || use_authorized_fetch() || $force_signature ) {
			$signer = Signature::verify_http_signature( $request );
			if ( \is_wp_error( $signer ) ) {
				return new \WP_Error(
					'activitypub_signature_verification',
					$signer->get_error_message(),
					array( 'status' => 401 )
				);
			}

			// Verify the signing key belongs to the activity actor.
			$key_id_check = $this->verify_key_id( $request, $signer );
			if ( \is_wp_error( $key_id_check ) ) {
				return $key_id_check;
			}
		}

		return true;
	}

	/**
	 * Check that the activity id and the activity actor share the same host.
	 *
	 * Incoming activities are stored and looked up under their own `id`, so an activity whose id
	 * points at another host can claim an entry that host owns: a later delivery of the genuine
	 * activity is then folded into the impostor's entry instead of creating its own, and the
	 * recipients of either one end up attached to the wrong actor's payload.
	 *
	 * The HTTP signature binds the signing key to the `actor`, never to the `id`, so a valid
	 * signer can otherwise put any host's id in the body. This is the only place the two are tied
	 * together. {@see \Activitypub\Collection\Interactions::add_reaction()} and
	 * {@see \Activitypub\Collection\Remote_Posts::add()} apply the same rule further in, to the
	 * reaction id and the object id.
	 *
	 * Deliberately runs ahead of `activitypub_defer_signature_verification` rather than beside the
	 * key binding. It needs nothing from the signature, so there is no reason to pay for one first,
	 * and the deferred `Delete` path reaches {@see \Activitypub\Tombstone::exists()}, which fetches
	 * the named object when the site holds a copy of it. A body that cannot even name itself
	 * consistently should not buy a request to another host.
	 *
	 * Passes when the body carries no id or no actor. Only a read (an authorized-fetch GET) gets here
	 * without an actor: {@see self::verify_signature()} rejects a delivery without a readable one
	 * first, and core rejects one without an id.
	 *
	 * @since 9.3.0
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @return true|\WP_Error True if valid, WP_Error on mismatch.
	 */
	private function verify_activity_id( $request ) {
		$json  = $request->get_json_params();
		$id    = isset( $json['id'] ) ? object_to_id( $json['id'] ) : null;
		$actor = isset( $json['actor'] ) ? object_to_id( $json['actor'] ) : null;

		if ( ! $id || ! $actor ) {
			return true;
		}

		if ( ! is_same_host( $id, $actor ) ) {
			return new \WP_Error(
				'activitypub_activity_id_mismatch',
				\__( 'Activity id and activity actor must be on the same host.', 'activitypub' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Check that the verified signing key belongs to the activity actor.
	 *
	 * Binds against the key owner that {@see Signature::verify_http_signature()} returns for the
	 * signature that actually verified. Re-parsing the headers here would be unsafe: a request can
	 * present several signature labels (or a draft and an RFC 9421 header) with different keyIds,
	 * and only the verifier knows which one validated.
	 *
	 * The owner is the actor {@see \Activitypub\Collection\Remote_Actors::get_public_key()} took the key from, the stored
	 * actor or the fetched one, and that lookup already requires it on the keyId's host. A keyId
	 * with no host (an `acct:` keyId) gets no key there. So comparing the owner with the actor
	 * also binds the hosts.
	 *
	 * @since 8.1.0
	 * @since 9.0.0 Added the `$key_id` parameter; binds against the verified keyId.
	 * @since 9.2.1 Reject a keyId or actor with no parsable host instead of allowing it.
	 * @since 9.4.0 The second parameter is the verified key's owner; it has to be the actor.
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @param string|null      $owner   The id of the actor that owns the verified key.
	 * @return true|\WP_Error True if valid, WP_Error on mismatch.
	 */
	private function verify_key_id( $request, $owner ) {
		$json  = $request->get_json_params();
		$actor = isset( $json['actor'] ) ? object_to_id( $json['actor'] ) : null;

		/*
		 * A signed request without a body actor (e.g. an authorized-fetch GET) has nothing to bind.
		 * A delivery always has one, see verify_signature().
		 */
		if ( ! $actor ) {
			return true;
		}

		/*
		 * The same host is not enough: on a server where users hold their own keys, one user's
		 * key would pass for another user on that server, so the key's owner has to be the actor.
		 * The stored actor the owner may come from can be trusted because this check is what keeps
		 * an Update from writing another actor's key into it. The host check fails closed on an
		 * identifier without a host, which could otherwise match itself.
		 */
		if ( ! is_same_host( $owner, $actor ) || $owner !== $actor ) {
			return new \WP_Error(
				'activitypub_key_actor_mismatch',
				\__( 'Signing key does not belong to the activity actor.', 'activitypub' ),
				array(
					'status' => 400,
					'type'   => 'https://w3id.org/fep/c180#principal-actor-mismatch',
					'title'  => 'Principal-actor mismatch',
				)
			);
		}

		return true;
	}

	/**
	 * Verify user authentication via OAuth.
	 *
	 * Determines the required scope from the HTTP method unless the caller names one:
	 * - GET, HEAD: read scope
	 * - POST, PUT, PATCH, DELETE: write scope
	 *
	 * A route whose method does not describe what it does passes its own scope. The proxy is a
	 * POST because the target URL travels in the body, but it only reads.
	 *
	 * If the request has a user_id parameter, also verifies that the
	 * authenticated user matches that actor.
	 *
	 * Application Passwords are not accepted directly on C2S endpoints.
	 *
	 * Security: `check_oauth_permission()` requires a valid Bearer token via
	 * `is_oauth_request()`. Cookie-authenticated sessions never satisfy that
	 * check, so a wp-admin session in another browser tab cannot be hijacked
	 * to drive C2S writes on behalf of the user (no CSRF path on this surface).
	 *
	 * @since 9.3.0 Added the `$scope` parameter.
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @param string|null      $scope   Optional. Scope to require instead of the method default. Default null.
	 * @return bool|\WP_Error True if authorized, WP_Error otherwise.
	 */
	public function verify_authentication( $request, $scope = null ) {
		if ( null === $scope ) {
			// Determine scope based on HTTP method.
			$method       = $request->get_method();
			$read_methods = array( 'GET', 'HEAD' );
			$scope        = \in_array( $method, $read_methods, true ) ? Scope::READ : Scope::WRITE;
		}

		$result = OAuth_Server::check_oauth_permission( $request, $scope );
		if ( true === $result ) {
			return $this->maybe_verify_owner( $request );
		}

		return $result;
	}

	/**
	 * Verify owner if user_id parameter is present.
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @return bool|\WP_Error True if authorized, WP_Error otherwise.
	 */
	private function maybe_verify_owner( $request ) {
		$user_id = $request->get_param( 'user_id' );

		if ( null === $user_id ) {
			return true;
		}

		return $this->verify_owner( $request );
	}

	/**
	 * Verify that the authenticated user matches the actor specified in the request.
	 *
	 * Checks that the user_id parameter matches the authenticated user.
	 * Works with both OAuth tokens and WordPress session auth (wp-login.php flow).
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @return bool|\WP_Error True if the user matches, WP_Error otherwise.
	 */
	public function verify_owner( $request ) {
		$user_id = $request->get_param( 'user_id' );

		// Validate the user exists.
		$user = Actors::get_by_id( $user_id );
		if ( \is_wp_error( $user ) ) {
			return $user;
		}

		/*
		 * Require an authenticated session before the identity-equality check below.
		 * Without this guard, anonymous requests with `user_id = 0` (blog actor)
		 * would match because `\get_current_user_id()` also returns `0`, exposing
		 * owner-only behaviors such as the hidden social graph for the blog actor.
		 */
		if ( ! \is_user_logged_in() ) {
			return new \WP_Error(
				'activitypub_forbidden',
				\__( 'You can only access your own resources.', 'activitypub' ),
				array(
					'status' => 403,
					'type'   => 'https://w3id.org/fep/c180#principal-not-authorized',
					'title'  => 'Principal not authorized',
				)
			);
		}

		if ( \get_current_user_id() === (int) $user_id ) {
			return true;
		}

		// The blog actor has no `wp_users` row, so the identity-equality check above
		// cannot match for a logged-in user. Delegate to the capability helper.
		if ( Actors::BLOG_USER_ID === (int) $user_id && user_can_act_as_blog() ) {
			return true;
		}

		return new \WP_Error(
			'activitypub_forbidden',
			\__( 'You can only access your own resources.', 'activitypub' ),
			array(
				'status' => 403,
				'type'   => 'https://w3id.org/fep/c180#principal-not-authorized',
				'title'  => 'Principal not authorized',
			)
		);
	}

	/**
	 * Check if the social graph should be shown for this request.
	 *
	 * Returns true if the social graph setting allows public display,
	 * or if the request is authenticated by the resource owner.
	 *
	 * @since 8.1.0
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @return bool True if the social graph should be shown.
	 */
	protected function show_social_graph( $request ) {
		$user_id = $request->get_param( 'user_id' );

		if ( Actors::show_social_graph( $user_id ) ) {
			return true;
		}

		return $this->owner_may_read( $request );
	}

	/**
	 * Whether the request comes from the actor's owner with permission to read.
	 *
	 * Ownership answers who the caller is; the scope answers what the caller was allowed to do with
	 * that identity. An OAuth caller's identity is established from any valid bearer whatever it was
	 * consented to, so reading owner-only material additionally requires the `read` scope. A
	 * WordPress session is not scope-limited.
	 *
	 * @since 9.4.0
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @return bool True if the owner may read owner-only material.
	 */
	protected function owner_may_read( $request ) {
		// Cheap guard first: verify_owner() resolves the actor before reaching its own login check.
		return \is_user_logged_in() && true === $this->verify_owner( $request ) && OAuth_Server::permits_scope( Scope::READ );
	}
}
