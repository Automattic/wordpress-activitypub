<?php
/**
 * Event Stream Trait file.
 *
 * Provides Server-Sent Events (SSE) functionality for real-time
 * ActivityPub collection updates and proxy streaming.
 *
 * @package Activitypub
 * @see https://swicg.github.io/activitypub-api/sse
 * @since 8.1.0
 */

namespace Activitypub\Rest;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Inbox;
use Activitypub\Collection\Outbox;
use Activitypub\OAuth\Scope;
use Activitypub\OAuth\Server as OAuth_Server;

use function Activitypub\resolve_public_host;


/**
 * Event Stream Trait.
 *
 * Provides SSE streaming capabilities for collection controllers
 * (Outbox, Inbox) and the Proxy controller.
 *
 * @since 8.1.0
 */
trait Event_Stream {
	/**
	 * How many seconds a stream runs before it ends and the client connects again.
	 *
	 * @var int
	 */
	private static $stream_lifetime = 300;

	/**
	 * Map of ActivityPub activity types to SSE event types.
	 *
	 * @see https://swicg.github.io/activitypub-api/sse
	 *
	 * @return array The event type map.
	 */
	protected static function get_event_type_map() {
		return array(
			'Create'   => 'Add',
			'Announce' => 'Add',
			'Like'     => 'Add',
			'Update'   => 'Update',
			'Delete'   => 'Delete',
			'Undo'     => 'Remove',
		);
	}

	/**
	 * Check permissions for the stream endpoint.
	 *
	 * Requires OAuth authentication with the read scope. The stream delivers the same
	 * activities as the paged collection, only as they happen, so it asks for the same scope.
	 * An account can have only a few streams open at once.
	 *
	 * Falls back to `access_token` query parameter for EventSource clients,
	 * since the browser EventSource API cannot send custom headers.
	 *
	 * @see https://swicg.github.io/activitypub-api/sse
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return bool|\WP_Error True if authorized, WP_Error otherwise.
	 */
	public function get_stream_permissions_check( $request ) {
		// If not already OAuth-authenticated, try the access_token query parameter.
		if ( ! OAuth_Server::is_oauth_request() ) {
			$this->authenticate_from_query_param();
		}

		$oauth_result = OAuth_Server::check_oauth_permission( $request, Scope::READ );

		if ( true !== $oauth_result ) {
			return $oauth_result;
		}

		$allowed = null === $request->get_param( 'user_id' ) ? true : $this->verify_owner( $request );

		// A caller who may open the stream needs a free place for it.
		return true === $allowed ? $this->claim_stream() : $allowed;
	}

	/**
	 * Take one of the caller's places for an open stream.
	 *
	 * The open streams are counted, not how often one is opened: a place is given back when
	 * the request ends, so a client that connects again is not held up by the stream it just
	 * lost. Every place is stored on its own, so giving one back never touches another stream's
	 * place, and a place that was never given back is free again once its stream would have
	 * ended. The count is not atomic, like every allowance here: two streams opened at the same
	 * moment can both get the last place.
	 *
	 * @since unreleased
	 *
	 * @return true|\WP_Error True when the caller has a place left, WP_Error otherwise.
	 */
	protected function claim_stream() {
		/** This filter is documented in includes/class-throttle.php */
		$limit = (int) \apply_filters( 'activitypub_rate_limit', 10, 'stream' );

		for ( $place = 0; $place < $limit; $place++ ) {
			$key = \sprintf( 'activitypub_stream_%d_%d', \get_current_user_id(), $place );

			if ( false !== \get_transient( $key ) ) {
				continue;
			}

			// Finding and reaching another server and its last read come on top of the time a stream runs.
			\set_transient( $key, 1, self::$stream_lifetime + 2 * MINUTE_IN_SECONDS );

			// The request ends when the stream does, whichever way that happens.
			\add_action(
				'shutdown',
				static function () use ( $key ) {
					\delete_transient( $key );
				}
			);

			return true;
		}

		return new \WP_Error(
			'activitypub_rate_limited',
			\__( 'Too many requests. Please try again later.', 'activitypub' ),
			array(
				'status' => 429,
				'type'   => 'https://w3id.org/fep/c180#rate-limit-exceeded',
				'title'  => 'Rate limit exceeded',
			)
		);
	}

	/**
	 * Authenticate from the access_token query parameter.
	 *
	 * The browser EventSource API cannot send custom headers, so SSE
	 * clients pass the OAuth token as a query parameter. This method
	 * injects it as an Authorization header and re-runs OAuth
	 * authentication so the server recognizes the request.
	 *
	 * @since 8.1.0
	 *
	 * @see https://swicg.github.io/activitypub-api/sse
	 *
	 * @return void
	 */
	private function authenticate_from_query_param() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Opaque auth token, must not be altered.
		if ( empty( $_GET['access_token'] ) || ! \is_string( $_GET['access_token'] ) ) {
			return;
		}

		$token_string = \wp_unslash( $_GET['access_token'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		// Reject tokens that are too long or contain unexpected characters.
		if ( \strlen( $token_string ) > 512 || \preg_match( '/[^A-Za-z0-9._~+\/-]/', $token_string ) ) {
			return;
		}

		// Inject as Authorization header so the OAuth server can find it, and put back whatever was there.
		$previous                      = $_SERVER['HTTP_AUTHORIZATION'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only saved to be restored.
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token_string;

		// Re-run OAuth authentication. The validated token is kept by the OAuth server.
		OAuth_Server::authenticate_oauth( null );

		if ( null === $previous ) {
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
		} else {
			$_SERVER['HTTP_AUTHORIZATION'] = $previous;
		}
	}

	/**
	 * Stream SSE events for a collection.
	 *
	 * Sends raw SSE output and calls exit.
	 *
	 * @param int    $user_id    The actor ID.
	 * @param string $collection The collection type ('outbox' or 'inbox').
	 *
	 * @return void
	 */
	protected function stream_collection( $user_id, $collection ) {
		// Allow PHP to detect client disconnects instead of auto-terminating.
		\ignore_user_abort( true );

		// Extend PHP execution time for long-lived SSE connections.
		\set_time_limit( 0 );

		$this->send_sse_headers();

		// Honor Last-Event-ID for reconnecting clients (per SSE spec).
		$last_event_id = isset( $_SERVER['HTTP_LAST_EVENT_ID'] )
			? \absint( \wp_unslash( $_SERVER['HTTP_LAST_EVENT_ID'] ) )
			: 0;

		// Use Last-Event-ID if provided, otherwise start from the latest item.
		$since_id    = $last_event_id ? $last_event_id : $this->get_latest_item_id( $user_id, $collection );
		$start       = \time();
		$last_signal = null;
		$has_more    = false;

		$this->send_sse_comment( 'connected' );

		while ( ( \time() - $start ) < self::$stream_lifetime ) {
			if ( \connection_aborted() ) {
				break;
			}

			/*
			 * This request runs for minutes, so drop what it cached: the signal and the new items are
			 * written by other requests, and both would otherwise be read from this request's cache.
			 */
			if ( \wp_cache_supports( 'flush_runtime' ) ) {
				\wp_cache_flush_runtime();
			}

			/*
			 * Every new item sets a new signal, so query the DB only when it changed since this stream
			 * last looked, or when the last query filled a page. It is never cleared here: other
			 * streams of the same user read it too. A persistent object cache is asked directly, so
			 * a drop-in without runtime flushing does not serve the first signal forever.
			 */
			$signal_key = \sprintf( 'activitypub_sse_signal_%s_%s', $user_id, $collection );
			$signal     = \wp_using_ext_object_cache() ? \wp_cache_get( $signal_key, 'transient', true ) : \get_transient( $signal_key );

			if ( $has_more || ( false !== $signal && $signal !== $last_signal ) ) {
				$last_signal = $signal;
				$new_items   = $this->get_new_items( $user_id, $collection, $since_id );
				$has_more    = \count( $new_items ) >= 20;

				foreach ( $new_items as $item ) {
					$this->send_sse_event( $item, $collection );

					if ( $item->ID > $since_id ) {
						$since_id = $item->ID;
					}
				}
			}

			$this->send_sse_comment( 'keepalive ' . \gmdate( 'c' ) );
			$this->flush_output();

			// phpcs:ignore WordPress.WP.AlternativeFunctions.sleep_sleep -- SSE long-polling requires blocking sleep.
			\sleep( 5 );
		}

		$this->send_sse_comment( 'timeout' );
		$this->flush_output();

		exit;
	}

	/**
	 * Open a streaming connection to a remote SSE endpoint and relay events.
	 *
	 * Uses PHP streams directly because the WordPress HTTP API
	 * does not support streaming responses.
	 *
	 * @param string $stream_url The remote eventStream URL.
	 *
	 * @return void
	 */
	protected function relay_remote_stream( $stream_url ) {
		\ignore_user_abort( true );

		// Extend PHP execution time for long-lived SSE connections.
		\set_time_limit( 0 );

		$parsed = \wp_parse_url( $stream_url );
		$host   = $parsed['host'];
		$port   = isset( $parsed['port'] ) ? $parsed['port'] : 443;
		$path   = isset( $parsed['path'] ) ? $parsed['path'] : '/';

		if ( isset( $parsed['query'] ) ) {
			$path .= '?' . $parsed['query'];
		}

		/*
		 * Resolve the host once and verify every returned address is public.
		 * stream_socket_client would otherwise do its own lookup, which opens
		 * a DNS-rebinding window after validate_url() already passed.
		 */
		$ip = resolve_public_host( $host );
		if ( false === $ip ) {
			\status_header( 502 );
			\header( 'Content-Type: application/json' );
			Server::send_cors_headers();
			echo \wp_json_encode(
				array(
					'code'    => 'activitypub_proxy_unsafe_host',
					'message' => \__( 'The remote eventStream host is not allowed.', 'activitypub' ),
				)
			);
			exit;
		}

		$context = \stream_context_create(
			array(
				'ssl' => array(
					'verify_peer'      => true,
					'verify_peer_name' => true,
					// Pin SNI / cert verification to the original hostname even though we connect by IP.
					'peer_name'        => $host,
				),
			)
		);

		$target = ( false !== \strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip ) . ':' . $port;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_stream_socket_client -- SSE proxy requires raw streaming.
		$stream = \stream_socket_client(
			'ssl://' . $target,
			$errno,
			$errstr,
			30,
			STREAM_CLIENT_CONNECT,
			$context
		);

		if ( ! $stream ) {
			\status_header( 502 );
			\header( 'Content-Type: application/json' );
			Server::send_cors_headers();
			echo \wp_json_encode(
				array(
					'code'    => 'activitypub_proxy_connection_failed',
					'message' => \__( 'Failed to connect to the remote eventStream.', 'activitypub' ),
				)
			);
			exit;
		}

		// Send the HTTP request.
		$request_headers  = "GET {$path} HTTP/1.1\r\n";
		$request_headers .= "Host: {$host}\r\n";
		$request_headers .= "Accept: text/event-stream\r\n";
		$request_headers .= "Cache-Control: no-cache\r\n";
		$request_headers .= "Connection: keep-alive\r\n";
		$request_headers .= "\r\n";

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Raw stream operation.
		\fwrite( $stream, $request_headers );

		// The response head has 15 seconds to arrive; the stream itself runs for minutes only once it did.
		if ( 200 !== $this->read_response_status( $stream, 15 ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Raw stream operation.
			\fclose( $stream );
			\status_header( 502 );
			\header( 'Content-Type: application/json' );
			Server::send_cors_headers();
			echo \wp_json_encode(
				array(
					'code'    => 'activitypub_proxy_stream_error',
					'message' => \__( 'The remote eventStream returned an error.', 'activitypub' ),
				)
			);
			exit;
		}

		// Send our own SSE headers and relay the remote stream.
		$this->send_sse_headers();
		$this->send_sse_comment( 'proxying ' . $host );

		$start = \time();

		/*
		 * The relay only writes lines of its own between two events of the remote stream, so the
		 * empty line that ends its own line never ends an event that is still arriving.
		 */
		$tail        = '';
		$event_ended = true;

		\stream_set_timeout( $stream, 10 );

		while ( ! \feof( $stream ) && ( \time() - $start ) < self::$stream_lifetime ) {
			if ( \connection_aborted() ) {
				break;
			}

			// Read what has arrived, so the lifetime of the stream is checked between two reads.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Raw stream operation.
			$chunk = \fread( $stream, 8192 );

			if ( false === $chunk || '' === $chunk ) {
				$meta = \stream_get_meta_data( $stream );

				if ( ! empty( $meta['timed_out'] ) ) {
					if ( $event_ended ) {
						$this->send_sse_comment( 'keepalive ' . \gmdate( 'c' ) );
						$this->flush_output();
					}

					continue;
				}

				break;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Relaying raw SSE protocol data.
			echo $chunk;
			$this->flush_output();

			// Two line ends take at most four bytes, and a chunk can end between them.
			$tail        = \substr( $tail . $chunk, -4 );
			$event_ended = $this->ends_event( $tail );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Raw stream operation.
		\fclose( $stream );

		if ( $event_ended ) {
			$this->send_sse_comment( 'proxy timeout' );
			$this->flush_output();
		}

		exit;
	}

	/**
	 * Check whether the bytes of a stream end between two events.
	 *
	 * An event ends with an empty line, whichever of the three line ends the remote uses.
	 *
	 * @since unreleased
	 *
	 * @param string $bytes The last bytes of the stream; four are enough.
	 *
	 * @return bool True when the bytes end with an empty line.
	 */
	protected function ends_event( $bytes ) {
		return "\n\n" === \substr( \str_replace( array( "\r\n", "\r" ), "\n", $bytes ), -2 );
	}

	/**
	 * Read the head of a remote response and return its status code.
	 *
	 * The whole head has to arrive within the given time and stay below 16 KB. It is read byte by
	 * byte, so the time is checked for all of it and no byte of the body is taken from the caller.
	 *
	 * @since unreleased
	 *
	 * @param resource $stream  The stream the request was sent on.
	 * @param int      $timeout How many seconds the whole head may take.
	 *
	 * @return int The status code, or 0 when no complete head arrived in time.
	 */
	protected function read_response_status( $stream, $timeout ) {
		$deadline = \time() + $timeout;
		$head     = '';

		// One byte per round, so the rounds count the size of the head.
		for ( $read = 0; $read < 16384; $read++ ) {
			$remaining = $deadline - \time();

			if ( $remaining <= 0 ) {
				return 0;
			}

			\stream_set_timeout( $stream, $remaining );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Raw stream operation.
			$byte = \fread( $stream, 1 );

			if ( false === $byte || '' === $byte ) {
				return 0;
			}

			$head .= $byte;

			// An empty line ends the head.
			if ( "\n\n" === \substr( $head, -2 ) || "\n\r\n" === \substr( $head, -3 ) ) {
				return \preg_match( '/^HTTP\/\d\.\d (\d{3})/', $head, $matches ) ? (int) $matches[1] : 0;
			}
		}

		return 0;
	}

	/**
	 * Send SSE-specific HTTP headers.
	 *
	 * @return void
	 */
	protected function send_sse_headers() {
		while ( \ob_get_level() > 0 ) {
			\ob_end_clean();
		}

		\status_header( 200 );
		\header( 'Content-Type: text/event-stream' );
		\header( 'Cache-Control: no-cache, no-store' );
		\header( 'Referrer-Policy: no-referrer' );
		\header( 'X-Accel-Buffering: no' );

		// SSE exits before rest_post_dispatch, so CORS must be sent directly.
		Server::send_cors_headers();
	}

	/**
	 * Send an SSE event for a collection item.
	 *
	 * @param \WP_Post $item       The collection post item.
	 * @param string   $collection The collection type ('outbox' or 'inbox').
	 *
	 * @return void
	 */
	protected function send_sse_event( $item, $collection ) {
		$event_type = $this->get_event_type( $item, $collection );
		$data       = $this->get_event_data( $item, $collection );

		if ( ! $data ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE protocol requires raw output.
		echo 'event: ' . $event_type . "\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE protocol requires raw JSON output.
		echo 'data: ' . \wp_json_encode( $data ) . "\n";
		echo 'id: ' . (int) $item->ID . "\n\n";
	}

	/**
	 * Send an SSE comment line.
	 *
	 * @param string $comment The comment text.
	 *
	 * @return void
	 */
	protected function send_sse_comment( $comment ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE protocol requires raw output.
		echo ': ' . $comment . "\n\n";
	}

	/**
	 * Flush all output buffers.
	 *
	 * @return void
	 */
	protected function flush_output() {
		if ( \ob_get_level() > 0 ) {
			\ob_flush();
		}
		\flush();
	}

	/**
	 * Get the SSE event type for a collection item.
	 *
	 * @param \WP_Post $item       The collection post item.
	 * @param string   $collection The collection type ('outbox' or 'inbox').
	 *
	 * @return string The SSE event type.
	 */
	protected function get_event_type( $item, $collection ) {
		if ( 'inbox' === $collection ) {
			return 'Add';
		}

		$activity_type  = \get_post_meta( $item->ID, '_activitypub_activity_type', true );
		$event_type_map = self::get_event_type_map();

		if ( isset( $event_type_map[ $activity_type ] ) ) {
			return $event_type_map[ $activity_type ];
		}

		return 'Add';
	}

	/**
	 * Get the activity data for a collection item.
	 *
	 * @param \WP_Post $item       The collection post item.
	 * @param string   $collection The collection type ('outbox' or 'inbox').
	 *
	 * @return array|null The activity data, or null on failure.
	 */
	protected function get_event_data( $item, $collection ) {
		if ( 'outbox' === $collection ) {
			$activity = Outbox::get_activity( $item );

			if ( \is_wp_error( $activity ) ) {
				return null;
			}

			return $activity->to_array( false );
		}

		$activity = Activity::init_from_json( $item->post_content );

		if ( \is_wp_error( $activity ) ) {
			return null;
		}

		$received = \get_post_datetime( $item, 'date', 'gmt' );

		// Reported the same way the listing reports it, so a client watching the stream and paging the collection agree.
		if ( ! $activity->get_published() && $received ) {
			// get_post_datetime() hands back the site timezone even for the GMT column, and the format ends in a literal `Z`.
			$activity->set_published( $received->setTimezone( new \DateTimeZone( 'UTC' ) )->format( ACTIVITYPUB_DATE_TIME_RFC3339 ) );
		}

		// The collection carries the JSON-LD context, and `bto`/`bcc` are stored for addressing only.
		return $activity->to_array( false );
	}

	/**
	 * Get the latest item ID for a collection.
	 *
	 * @param int    $user_id    The actor ID.
	 * @param string $collection The collection type ('outbox' or 'inbox').
	 *
	 * @return int The latest post ID, or 0 if empty.
	 */
	protected function get_latest_item_id( $user_id, $collection ) {
		$post_type = 'outbox' === $collection ? Outbox::POST_TYPE : Inbox::POST_TYPE;

		$args = array(
			'post_type'      => $post_type,
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
		);

		if ( 'outbox' === $collection ) {
			$args['author'] = $user_id > 0 ? $user_id : null;
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = array(
				array(
					'key'   => '_activitypub_activity_actor',
					'value' => Actors::get_type_by_id( $user_id ),
				),
			);
		} else {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = array(
				array(
					'key'   => '_activitypub_user_id',
					'value' => $user_id,
				),
			);
		}

		$query = new \WP_Query( $args );

		return ! empty( $query->posts ) ? (int) $query->posts[0] : 0;
	}

	/**
	 * Get the eventStream URL for a collection.
	 *
	 * @param int    $user_id    The actor ID.
	 * @param string $collection The collection type ('outbox' or 'inbox').
	 *
	 * @return string The eventStream URL.
	 */
	public function get_stream_url( $user_id, $collection ) {
		return \rest_url( \sprintf( '%s/actors/%d/%s/stream', $this->namespace, $user_id, $collection ) );
	}

	/**
	 * Get new collection items since a given ID.
	 *
	 * @param int    $user_id    The actor ID.
	 * @param string $collection The collection type ('outbox' or 'inbox').
	 * @param int    $since_id   Only return items with ID greater than this.
	 *
	 * @return \WP_Post[] Array of new post items.
	 */
	protected function get_new_items( $user_id, $collection, $since_id ) {
		$post_type = 'outbox' === $collection ? Outbox::POST_TYPE : Inbox::POST_TYPE;

		$args = array(
			'post_type'      => $post_type,
			'post_status'    => 'any',
			'posts_per_page' => 20,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => true,
			// The stream runs for minutes; a cached result of this request would hide new items.
			'cache_results'  => false,
		);

		if ( 'outbox' === $collection ) {
			$args['author'] = $user_id > 0 ? $user_id : null;
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = array(
				array(
					'key'   => '_activitypub_activity_actor',
					'value' => Actors::get_type_by_id( $user_id ),
				),
			);
		} else {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = array(
				array(
					'key'   => '_activitypub_user_id',
					'value' => $user_id,
				),
			);
		}

		if ( $since_id > 0 ) {
			$where_filter = function ( $where ) use ( $since_id ) {
				global $wpdb;
				$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $since_id );
				return $where;
			};
			\add_filter( 'posts_where', $where_filter );
		}

		$query = new \WP_Query( $args );

		if ( $since_id > 0 ) {
			\remove_filter( 'posts_where', $where_filter );
		}

		return $query->posts;
	}
}
