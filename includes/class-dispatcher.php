<?php
/**
 * ActivityPub Dispatcher Class.
 *
 * @package Activitypub
 */

namespace Activitypub;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Outbox;

/**
 * ActivityPub Dispatcher Class.
 *
 * @author Matthias Pfefferle
 *
 * @see https://www.w3.org/TR/activitypub/
 */
class Dispatcher {
	/**
	 * Batch size.
	 *
	 * @deprecated 7.6.0 Use {@see Dispatcher::get_batch_size()}.
	 *
	 * @var int
	 */
	public static $batch_size = ACTIVITYPUB_OUTBOX_PROCESSING_BATCH_SIZE;

	/**
	 * Initialize the class, registering WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		\add_action( 'activitypub_process_outbox', array( self::class, 'process_outbox' ) );

		\add_action( 'post_activitypub_add_to_outbox', array( self::class, 'fire_outbox_handlers' ), 5, 2 );
		\add_action( 'post_activitypub_add_to_outbox', array( self::class, 'send_immediate_accept' ), 10, 2 );

		// Default filters to add Inboxes to sent to.
		\add_filter( 'activitypub_additional_inboxes', array( self::class, 'add_inboxes_by_mentioned_actors' ), 10, 3 );
		\add_filter( 'activitypub_additional_inboxes', array( self::class, 'add_inboxes_of_replied_urls' ), 10, 3 );
		\add_filter( 'activitypub_additional_inboxes', array( self::class, 'add_inboxes_of_relays' ), 10, 3 );

		Scheduler::register_async_batch_callback( 'activitypub_send_activity', array( self::class, 'send_to_followers' ) );
		Scheduler::register_async_batch_callback( 'activitypub_retry_activity', array( self::class, 'retry_send_to_followers' ) );
	}

	/**
	 * Get the batch size for processing outbox items.
	 *
	 * @return int The batch size.
	 */
	public static function get_batch_size() {
		/**
		 * Filters the batch size for processing outbox items.
		 *
		 * @param int $batch_size The batch size. Default ACTIVITYPUB_OUTBOX_PROCESSING_BATCH_SIZE.
		 */
		return \apply_filters( 'activitypub_dispatcher_batch_size', ACTIVITYPUB_OUTBOX_PROCESSING_BATCH_SIZE );
	}

	/**
	 * Get the maximum number of retry attempts.
	 *
	 * @return int The maximum number of retry attempts.
	 */
	public static function get_retry_max_attempts() {
		/**
		 * Filters the maximum number of retry attempts.
		 *
		 * @param int $retry_max_attempts The maximum number of retry attempts. Default ACTIVITYPUB_OUTBOX_RETRY_MAX_ATTEMPTS.
		 */
		return \apply_filters( 'activitypub_dispatcher_retry_max_attempts', 3 );
	}

	/**
	 * Get the retry delay unit (in seconds).
	 *
	 * Used to calculate exponential backoff: time() + (attempt * attempt * retry_delay_unit).
	 *
	 * @return int The retry delay unit in seconds.
	 */
	public static function get_retry_delay() {
		/**
		 * Filters the retry delay unit (in seconds).
		 *
		 * Used to calculate exponential backoff: time() + (attempt * attempt * retry_delay_unit).
		 *
		 * @param int $retry_delay_unit The retry delay unit in seconds. Default ACTIVITYPUB_OUTBOX_RETRY_DELAY_UNIT.
		 */
		return \apply_filters( 'activitypub_dispatcher_retry_delay', HOUR_IN_SECONDS );
	}

	/**
	 * Get the error codes that qualify for a retry.
	 *
	 * @see https://github.com/tfredrich/RestApiTutorial.com/blob/fd08b0f67f07450521d143b123cd6e1846cb2e3b/content/advanced/responses/retries.md
	 *
	 * @return int[] The error codes.
	 */
	public static function get_retry_error_codes() {
		/**
		 * Filters the error codes that qualify for a retry.
		 *
		 * @param int[] $retry_error_codes The error codes. Default array( 408, 429, 500, 502, 503, 504 ).
		 */
		return \apply_filters( 'activitypub_dispatcher_retry_error_codes', ACTIVITYPUB_RETRY_ERROR_CODES );
	}

	/**
	 * Process the outbox.
	 *
	 * @param int $id The outbox ID.
	 *
	 * @return void
	 */
	public static function process_outbox( $id ) {
		$outbox_item = \get_post( $id );

		// If the activity is not a post, return.
		if ( ! $outbox_item ) {
			return;
		}

		$type  = \get_post_meta( $outbox_item->ID, '_activitypub_activity_type', true );
		$actor = Outbox::get_actor( $outbox_item );
		if ( \is_wp_error( $actor ) && 'Delete' !== $type ) {
			// If the actor is not found, publish the post and don't try again.
			\wp_publish_post( $outbox_item );
			return;
		}

		$activity = Outbox::get_activity( $outbox_item );

		if ( \is_wp_error( $activity ) ) {
			// Nothing can be sent from a row we cannot read, so publish it and do not try again.
			\wp_publish_post( $outbox_item );
			// A rescheduled row can still carry the offset of the batch it was in, and reschedule() does not clear it.
			\delete_post_meta( $outbox_item->ID, '_activitypub_outbox_offset' );

			return;
		}

		// Send to mentioned and replied-to users. Everyone other than followers.
		self::send_to_additional_inboxes( $activity, (int) $outbox_item->post_author, $outbox_item );

		if ( self::should_send_to_followers( $activity, $actor, $outbox_item ) ) {
			\do_action(
				'activitypub_send_activity',
				$outbox_item->ID,
				self::get_batch_size(),
				\get_post_meta( $outbox_item->ID, '_activitypub_outbox_offset', true ) ?: 0 // phpcs:ignore
			);
		} else {
			// No followers to process for this update. We're done.
			\wp_publish_post( $outbox_item );
			\delete_post_meta( $outbox_item->ID, '_activitypub_outbox_offset' );
		}
	}

	/**
	 * Asynchronously runs batch processing routines.
	 *
	 * @param int      $outbox_item_id The Outbox item ID.
	 * @param int|null $batch_size     Optional. The batch size. Default null (uses filtered batch size).
	 * @param int      $offset         Optional. The offset. Default 0.
	 *
	 * @return array|void The next batch of followers to process, or void if done.
	 */
	public static function send_to_followers( $outbox_item_id, $batch_size = ACTIVITYPUB_OUTBOX_PROCESSING_BATCH_SIZE, $offset = 0 ) {
		if ( null === $batch_size ) {
			$batch_size = self::get_batch_size();
		}

		$outbox_item = \get_post( $outbox_item_id );

		if ( ! $outbox_item ) {
			return;
		}

		$activity = Outbox::get_activity( $outbox_item_id );

		if ( \is_wp_error( $activity ) ) {
			// Nothing can be sent from a row we cannot read, so publish it and do not try again.
			\wp_publish_post( $outbox_item );
			\delete_post_meta( $outbox_item_id, '_activitypub_outbox_offset' );

			return;
		}

		$json    = $activity->to_json();
		$inboxes = Followers::get_inboxes_for_activity( $json, (int) $outbox_item->post_author, $batch_size, $offset );
		$retries = self::send_to_inboxes( $inboxes, $outbox_item_id );

		// Retry failed inboxes.
		if ( ! empty( $retries ) ) {
			self::schedule_retry( $retries, $outbox_item_id );
		}

		if ( \is_countable( $inboxes ) && \count( $inboxes ) < $batch_size ) {
			\delete_post_meta( $outbox_item_id, '_activitypub_outbox_offset' );

			/**
			 * Fires when the followers are complete.
			 *
			 * @param array  $inboxes        The inboxes.
			 * @param string $json           The ActivityPub Activity JSON
			 * @param int    $actor_id       The actor ID.
			 * @param int    $outbox_item_id The Outbox item ID.
			 * @param int    $batch_size     The batch size.
			 * @param int    $offset         The offset.
			 */
			\do_action( 'activitypub_outbox_processing_complete', $inboxes, $json, $outbox_item->post_author, $outbox_item_id, $batch_size, $offset );

			// No more followers to process for this update.
			\wp_publish_post( $outbox_item_id );
		} else {
			\update_post_meta( $outbox_item_id, '_activitypub_outbox_offset', $offset + $batch_size );

			/**
			 * Fires when the batch of followers is complete.
			 *
			 * @param array  $inboxes        The inboxes.
			 * @param string $json           The ActivityPub Activity JSON
			 * @param int    $actor_id       The actor ID.
			 * @param int    $outbox_item_id The Outbox item ID.
			 * @param int    $batch_size     The batch size.
			 * @param int    $offset         The offset.
			 */
			\do_action( 'activitypub_outbox_processing_batch_complete', $inboxes, $json, $outbox_item->post_author, $outbox_item_id, $batch_size, $offset );

			return array( $outbox_item_id, $batch_size, $offset + $batch_size );
		}
	}

	/**
	 * Retry sending to followers.
	 *
	 * @param string $transient_key  The key to retrieve retry inboxes.
	 * @param int    $outbox_item_id The Outbox item ID.
	 * @param int    $attempt        The attempt number.
	 *
	 * @return void
	 */
	public static function retry_send_to_followers( $transient_key, $outbox_item_id, $attempt = 1 ) {
		$inboxes = \get_transient( $transient_key );
		if ( false === $inboxes ) {
			return;
		}

		// Delete the transient as we no longer need it.
		\delete_transient( $transient_key );

		$retries = self::send_to_inboxes( $inboxes, $outbox_item_id );

		// Retry failed inboxes.
		if ( ++$attempt < self::get_retry_max_attempts() && ! empty( $retries ) ) {
			self::schedule_retry( $retries, $outbox_item_id, $attempt );
		}
	}

	/**
	 * Send to inboxes.
	 *
	 * @param array $inboxes        The inboxes to notify.
	 * @param int   $outbox_item_id The Outbox item ID.
	 * @return array The failed inboxes.
	 */
	private static function send_to_inboxes( $inboxes, $outbox_item_id ) {
		$activity = Outbox::get_activity( $outbox_item_id );

		if ( \is_wp_error( $activity ) ) {
			// Nothing can be sent from a row we cannot read, so publish it and do not try again.
			\wp_publish_post( $outbox_item_id );
			\delete_post_meta( $outbox_item_id, '_activitypub_outbox_offset' );

			return array();
		}

		/**
		 * Filters the inboxes an Activity is about to be sent to.
		 *
		 * Runs for every delivery: the first one, each batch of followers and each retry. Return an
		 * empty array to stop the Activity, for example when the site is no longer public. The
		 * actions for a finished batch still get the list as it was before this filter.
		 *
		 * @since unreleased
		 *
		 * @param string[] $inboxes        The inboxes to send to.
		 * @param Activity $activity       The Activity.
		 * @param int      $outbox_item_id The Outbox item ID.
		 */
		$inboxes = \apply_filters( 'activitypub_delivery_inboxes', $inboxes, $activity, $outbox_item_id );
		$inboxes = \is_array( $inboxes ) ? $inboxes : array();

		$json = $activity->to_json();

		$retries = array();

		/**
		 * Fires before sending an Activity to inboxes.
		 *
		 * @param string $json           The ActivityPub Activity JSON.
		 * @param array  $inboxes        The inboxes to send to.
		 * @param int    $outbox_item_id The Outbox item ID.
		 */
		\do_action( 'activitypub_pre_send_to_inboxes', $json, $inboxes, $outbox_item_id );

		$outbox_item = \get_post( $outbox_item_id );

		/*
		 * A local inbox skips the signature check, so it only takes an activity in the name of the
		 * actor the row is sent as, the actor whose key signs it for every other inbox. That actor is
		 * recorded when the row is queued; rows queued before that resolve it now.
		 */
		$sender_id = \get_post_meta( $outbox_item->ID, '_activitypub_activity_actor_id', true );
		if ( ! $sender_id ) {
			$sender    = Outbox::get_actor( $outbox_item );
			$sender_id = \is_wp_error( $sender ) ? '' : $sender->get_id();
		}
		$is_owner = $sender_id && object_to_id( $activity->get_actor() ) === $sender_id;

		foreach ( $inboxes as $inbox ) {
			// Handle local inboxes via internal REST API, remote via HTTP.
			if ( is_same_domain( $inbox ) ) {
				$result = $is_owner
					? self::send_to_local_inbox( $inbox, $json )
					: new \WP_Error( 'activitypub_actor_mismatch', 'The activity is not in the name of the actor that sends it.', array( 'status' => 403 ) );
			} else {
				$result = safe_remote_post( $inbox, $json, (int) $outbox_item->post_author );
			}

			if ( \is_wp_error( $result ) && \in_array( $result->get_error_code(), self::get_retry_error_codes(), true ) ) {
				$retries[] = $inbox;
			}

			/**
			 * Fires after an Activity has been sent to an inbox.
			 *
			 * @param array  $result         The result of the internal or remote post request.
			 * @param string $inbox          The inbox URL.
			 * @param string $json           The ActivityPub Activity JSON.
			 * @param int    $actor_id       The actor ID.
			 * @param int    $outbox_item_id The Outbox item ID.
			 */
			\do_action( 'activitypub_sent_to_inbox', $result, $inbox, $json, $outbox_item->post_author, $outbox_item_id );
		}

		return $retries;
	}

	/**
	 * Send an activity to a local inbox via internal REST API request.
	 *
	 * @param string $inbox_url The local inbox URL.
	 * @param string $json      The ActivityPub Activity JSON.
	 * @return array|\WP_Error The result in the format of a remote post response, or WP_Error on failure.
	 */
	private static function send_to_local_inbox( $inbox_url, $json ) {
		// Core resolves the route for subdirectory installs and every permalink setting.
		$url_request = \WP_REST_Request::from_url( $inbox_url );
		$rest_route  = $url_request ? $url_request->get_route() : '';

		/*
		 * The inbox URL comes from a remote actor document, and signature verification is deferred below,
		 * so only the shared inbox and an actor inbox may be reached this way.
		 */
		$inbox_route = \sprintf( '#^/%s/(?:(?:users|actors)/-?\d+/)?inbox$#', \preg_quote( ACTIVITYPUB_REST_NAMESPACE, '#' ) );
		if ( ! \preg_match( $inbox_route, $rest_route ) ) {
			return new \WP_Error( 'activitypub_invalid_inbox', 'The local inbox is not an ActivityPub inbox.', array( 'status' => 400 ) );
		}

		// Create a REST request.
		$request = new \WP_REST_Request( 'POST', $rest_route );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( $json );
		$request->get_json_params();

		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		$response = \rest_do_request( $request );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );

		// Return result in format similar to remote post response.
		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return array(
			'response' => array(
				'code' => $response->get_status(),
			),
			'body'     => \wp_json_encode( $response->get_data() ),
		);
	}

	/**
	 * Schedule a retry.
	 *
	 * @param array $retries        The inboxes to retry.
	 * @param int   $outbox_item_id The Outbox item ID.
	 * @param int   $attempt        Optional. The attempt number. Default 1.
	 *
	 * @return void
	 */
	private static function schedule_retry( $retries, $outbox_item_id, $attempt = 1 ) {
		$transient_key = 'activitypub_retry_' . \wp_generate_password( 12, false );
		\set_transient( $transient_key, $retries, WEEK_IN_SECONDS );

		\wp_schedule_single_event(
			\time() + ( $attempt * $attempt * self::get_retry_delay() ),
			'activitypub_retry_activity',
			array( $transient_key, $outbox_item_id, $attempt )
		);
	}

	/**
	 * Send an Activity to a custom list of inboxes, like mentioned users or replied-to posts.
	 *
	 * For all custom implementations, please use the `activitypub_additional_inboxes` filter.
	 *
	 * @param Activity $activity    The ActivityPub Activity.
	 * @param int      $actor_id    The actor ID.
	 * @param \WP_Post $outbox_item The WordPress object.
	 *
	 * @return void
	 */
	private static function send_to_additional_inboxes( $activity, $actor_id, $outbox_item = null ) {
		/**
		 * Filters the list of inboxes to send the Activity to.
		 *
		 * @param array    $inboxes  The list of inboxes to send to.
		 * @param int      $actor_id The actor ID.
		 * @param Activity $activity The ActivityPub Activity.
		 */
		$inboxes = \apply_filters( 'activitypub_additional_inboxes', array(), $actor_id, $activity );
		$inboxes = \array_unique( $inboxes );

		$retries = self::send_to_inboxes( $inboxes, $outbox_item->ID );

		// Retry failed inboxes.
		if ( ! empty( $retries ) ) {
			self::schedule_retry( $retries, $outbox_item->ID );
		}
	}

	/**
	 * Default filter to add Inboxes of Mentioned Actors
	 *
	 * @param array    $inboxes  The list of Inboxes.
	 * @param int      $actor_id The WordPress Actor-ID.
	 * @param Activity $activity The ActivityPub Activity.
	 *
	 * @return array The filtered Inboxes.
	 */
	public static function add_inboxes_by_mentioned_actors( $inboxes, $actor_id, $activity ) {
		$cc = $activity->get_cc() ?? array();
		$to = $activity->get_to() ?? array();

		$audience = \array_merge( $cc, $to );

		// Remove "public placeholder" from the audience.
		$audience = \array_diff( $audience, ACTIVITYPUB_PUBLIC_AUDIENCE_IDENTIFIERS );

		if ( $audience ) {
			$mentioned_inboxes = Mention::get_inboxes( $audience );

			return \array_merge( $inboxes, $mentioned_inboxes );
		}

		return $inboxes;
	}

	/**
	 * Default filter to add Inboxes of Posts that are set as `in-reply-to`
	 *
	 * @param array    $inboxes  The list of Inboxes.
	 * @param int      $actor_id The WordPress Actor-ID.
	 * @param Activity $activity The ActivityPub Activity.
	 *
	 * @return array The filtered Inboxes
	 */
	public static function add_inboxes_of_replied_urls( $inboxes, $actor_id, $activity ) {
		$in_reply_to = $activity->get_in_reply_to();

		if ( ! $in_reply_to ) {
			return $inboxes;
		}

		if ( ! \is_array( $in_reply_to ) ) {
			$in_reply_to = array( $in_reply_to );
		}

		foreach ( $in_reply_to as $url ) {
			// No need to self-notify.
			if ( is_same_domain( $url ) ) {
				continue;
			}

			$object = Proxy::get( $url );

			if (
				! $object ||
				\is_wp_error( $object ) ||
				empty( $object['attributedTo'] )
			) {
				continue;
			}

			$actor = object_to_id( $object['attributedTo'] );
			$actor = Proxy::get( $actor );

			if ( ! $actor || \is_wp_error( $actor ) ) {
				continue;
			}

			if ( ! empty( $actor['endpoints']['sharedInbox'] ) ) {
				$inboxes[] = $actor['endpoints']['sharedInbox'];
			} elseif ( ! empty( $actor['inbox'] ) ) {
				$inboxes[] = $actor['inbox'];
			}
		}

		return $inboxes;
	}

	/**
	 * Check if an Activity should be sent to followers.
	 *
	 * @param Activity                                        $activity    The Activity object.
	 * @param \Activitypub\Model\User|\Activitypub\Model\Blog $actor       The Actor object.
	 * @param \WP_Post                                        $outbox_item The Outbox item.
	 *
	 * @return boolean True if the Activity should be sent to followers, false if not.
	 */
	protected static function should_send_to_followers( $activity, $actor, $outbox_item ) {
		$cc  = (array) ( $activity->get_cc() ?? array() );
		$to  = (array) ( $activity->get_to() ?? array() );
		$bcc = (array) ( $activity->get_bcc() ?? array() );
		$bto = (array) ( $activity->get_bto() ?? array() );

		$audience = \array_merge( $cc, $to, $bcc, $bto );

		$send = (
			// Check if activity is public.
			is_activity_public( $activity ) ||
			// ...or check if follower endpoint is set.
			\in_array( $actor->get_followers(), $audience, true )
		);

		if ( $send ) {
			$followers = Followers::get_inboxes_for_activity( $activity->to_json(), (int) $outbox_item->post_author );

			// Only send if there are followers to send to.
			$send = ! \is_countable( $followers ) || 0 < \count( $followers );
		}

		/**
		 * Filters whether to send an Activity to followers.
		 *
		 * @param bool     $send_activity_to_followers Whether to send the Activity to followers.
		 * @param Activity $activity                   The ActivityPub Activity.
		 * @param int      $actor_id                   The actor ID.
		 * @param \WP_Post $outbox_item                The WordPress object.
		 */
		return \apply_filters( 'activitypub_send_activity_to_followers', $send, $activity, $outbox_item->post_author, $outbox_item );
	}

	/**
	 * Add Inboxes of Relays.
	 *
	 * @param array    $inboxes  The list of Inboxes.
	 * @param int      $actor_id The Actor-ID.
	 * @param Activity $activity The ActivityPub Activity.
	 *
	 * @return array The filtered Inboxes.
	 */
	public static function add_inboxes_of_relays( $inboxes, $actor_id, $activity ) {
		// Check if activity is public.
		if ( ! is_activity_public( $activity ) ) {
			return $inboxes;
		}

		$relays = \get_option( 'activitypub_relays', array() );

		if ( empty( $relays ) ) {
			return $inboxes;
		}

		return \array_merge( $inboxes, $relays );
	}

	/**
	 * Fire outbox handlers for activities.
	 *
	 * Triggers activity type-specific handlers to process outbox activities,
	 * allowing handlers to create WordPress posts or perform other side effects.
	 *
	 * @param int      $outbox_id The Outbox item ID.
	 * @param Activity $activity  The Activity that was just added to the Outbox.
	 *
	 * @return void
	 */
	public static function fire_outbox_handlers( $outbox_id, $activity ) {
		$outbox_item = \get_post( $outbox_id );

		if ( ! $outbox_item ) {
			return;
		}

		$type    = $activity->get_type();
		$user_id = $outbox_item->post_author;
		$data    = $activity->to_array( false );

		/**
		 * Fires when an activity has been added to the outbox.
		 *
		 * Handlers can implement side effects like creating WordPress posts.
		 *
		 * @param array    $data       The activity data array.
		 * @param int      $user_id    The user ID.
		 * @param Activity $activity   The Activity object.
		 * @param int      $outbox_id  The outbox post ID.
		 */
		\do_action( 'activitypub_handled_outbox_' . \strtolower( $type ), $data, $user_id, $activity, $outbox_id );
	}

	/**
	 * Send an immediate Accept activity for the given Outbox item.
	 *
	 * @param int      $outbox_id The Outbox item ID.
	 * @param Activity $activity  The Activity that was just added to the Outbox.
	 *
	 * @return void
	 */
	public static function send_immediate_accept( $outbox_id, $activity ) {
		$outbox_item = \get_post( $outbox_id );

		if ( ! $outbox_item || 'Accept' !== $activity->get_type() ) {
			return;
		}

		// Send to mentioned and replied-to users. Everyone other than followers.
		self::send_to_additional_inboxes( $activity, (int) $outbox_item->post_author, $outbox_item );
	}
}
