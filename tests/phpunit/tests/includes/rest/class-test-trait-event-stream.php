<?php
/**
 * Test Event Stream Trait.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Rest;

use Activitypub\Collection\Outbox;
use Activitypub\OAuth\Client;
use Activitypub\OAuth\Scope;
use Activitypub\OAuth\Server as OAuth_Server;
use Activitypub\OAuth\Token;
use Activitypub\Rest\Event_Stream;
use Activitypub\Rest\Verification;
use Activitypub\Tests\OAuth_Token_Stub;

use function Activitypub\add_to_outbox;

/**
 * Test Event Stream Trait.
 *
 * @group rest
 * @coversDefaultClass \Activitypub\Rest\Event_Stream
 */
class Test_Trait_Event_Stream extends \WP_UnitTestCase {
	use OAuth_Token_Stub;


	/**
	 * Test class instance that uses the trait.
	 *
	 * @var object
	 */
	protected $instance;

	/**
	 * Test user ID.
	 *
	 * @var int
	 */
	protected $user_id;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();

		$this->user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'ID', $this->user_id )->add_cap( 'activitypub' );

		// Prevent outbox processing from dispatching during tests.
		\remove_all_actions( 'activitypub_process_outbox' );

		// Create a test class that uses the trait, exposing protected methods.
		$this->instance = new class() extends \WP_REST_Controller {
			use Event_Stream;
			use Verification;

			/**
			 * The namespace of this controller's route.
			 *
			 * @var string
			 */
			protected $namespace = ACTIVITYPUB_REST_NAMESPACE;

			/**
			 * Expose get_event_type for testing.
			 *
			 * @param \WP_Post $item       The post item.
			 * @param string   $collection The collection type.
			 * @return string The event type.
			 */
			public function test_get_event_type( $item, $collection ) {
				return $this->get_event_type( $item, $collection );
			}

			/**
			 * Expose get_event_data for testing.
			 *
			 * @param \WP_Post $item       The post item.
			 * @param string   $collection The collection type.
			 * @return array|null The event data.
			 */
			public function test_get_event_data( $item, $collection ) {
				return $this->get_event_data( $item, $collection );
			}

			/**
			 * Expose get_new_items for testing.
			 *
			 * @param int    $user_id    The actor ID.
			 * @param string $collection The collection type.
			 * @param int    $since_id   Items after this ID.
			 * @return \WP_Post[] The new items.
			 */
			public function test_get_new_items( $user_id, $collection, $since_id ) {
				return $this->get_new_items( $user_id, $collection, $since_id );
			}

			/**
			 * Expose get_latest_item_id for testing.
			 *
			 * @param int    $user_id    The actor ID.
			 * @param string $collection The collection type.
			 * @return int The latest item ID.
			 */
			public function test_get_latest_item_id( $user_id, $collection ) {
				return $this->get_latest_item_id( $user_id, $collection );
			}

			/**
			 * Expose ends_event for testing.
			 *
			 * @param string $bytes The last bytes of the stream.
			 * @return bool Whether they end between two events.
			 */
			public function test_ends_event( $bytes ) {
				return $this->ends_event( $bytes );
			}

			/**
			 * Expose read_response_status for testing.
			 *
			 * @param resource $stream  The stream.
			 * @param int      $timeout The time the head may take.
			 * @return int The status code.
			 */
			public function test_read_response_status( $stream, $timeout ) {
				return $this->read_response_status( $stream, $timeout );
			}

			/**
			 * Expose get_event_type_map for testing.
			 *
			 * @return array The event type map.
			 */
			public static function test_get_event_type_map() {
				return self::get_event_type_map();
			}
		};
	}

	/**
	 * Test that outbox stream route is registered.
	 *
	 * @covers ::get_stream_permissions_check
	 */
	public function test_outbox_stream_route_is_registered() {
		$routes = \rest_get_server()->get_routes();

		$this->assertArrayHasKey(
			'/' . ACTIVITYPUB_REST_NAMESPACE . '/(?:users|actors)/(?P<user_id>[-]?\d+)/outbox/stream',
			$routes,
			'Outbox stream route should be registered.'
		);
	}

	/**
	 * Test that inbox stream route is registered.
	 *
	 * @covers ::get_stream_permissions_check
	 */
	public function test_inbox_stream_route_is_registered() {
		$routes = \rest_get_server()->get_routes();

		$this->assertArrayHasKey(
			'/' . ACTIVITYPUB_REST_NAMESPACE . '/(?:users|actors)\/(?P<user_id>[-]?\d+)/inbox/stream',
			$routes,
			'Inbox stream route should be registered.'
		);
	}

	/**
	 * Test that eventStream URL is present in outbox response.
	 *
	 * @covers ::get_stream_url
	 */
	public function test_outbox_response_contains_event_stream_url() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$request  = new \WP_REST_Request( 'GET', sprintf( '/%s/actors/%s/outbox', ACTIVITYPUB_REST_NAMESPACE, $this->user_id ) );
		$response = \rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'eventStream', $data, 'Outbox response should contain eventStream URL.' );
		$this->assertStringContainsString( '/outbox/stream', $data['eventStream'] );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Test that eventStream URL is present in inbox response.
	 *
	 * @covers ::get_stream_url
	 */
	public function test_inbox_response_contains_event_stream_url() {
		\add_filter( 'activitypub_oauth_check_permission', '__return_true' );

		\wp_set_current_user( $this->user_id );

		$request  = new \WP_REST_Request( 'GET', sprintf( '/%s/actors/%s/inbox', ACTIVITYPUB_REST_NAMESPACE, $this->user_id ) );
		$response = \rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'eventStream', $data, 'Inbox response should contain eventStream URL.' );
		$this->assertStringContainsString( '/inbox/stream', $data['eventStream'] );

		\remove_filter( 'activitypub_oauth_check_permission', '__return_true' );
	}

	/**
	 * Test get_event_type for outbox Create activity.
	 *
	 * @covers ::get_event_type
	 */
	public function test_get_event_type_outbox_create() {
		$post = self::factory()->post->create_and_get();
		\update_post_meta( $post->ID, '_activitypub_activity_type', 'Create' );

		$this->assertEquals( 'Add', $this->instance->test_get_event_type( $post, 'outbox' ) );
	}

	/**
	 * Test get_event_type for outbox Update activity.
	 *
	 * @covers ::get_event_type
	 */
	public function test_get_event_type_outbox_update() {
		$post = self::factory()->post->create_and_get();
		\update_post_meta( $post->ID, '_activitypub_activity_type', 'Update' );

		$this->assertEquals( 'Update', $this->instance->test_get_event_type( $post, 'outbox' ) );
	}

	/**
	 * Test get_event_type for outbox Delete activity.
	 *
	 * @covers ::get_event_type
	 */
	public function test_get_event_type_outbox_delete() {
		$post = self::factory()->post->create_and_get();
		\update_post_meta( $post->ID, '_activitypub_activity_type', 'Delete' );

		$this->assertEquals( 'Delete', $this->instance->test_get_event_type( $post, 'outbox' ) );
	}

	/**
	 * Test get_event_type for outbox Undo activity.
	 *
	 * @covers ::get_event_type
	 */
	public function test_get_event_type_outbox_undo() {
		$post = self::factory()->post->create_and_get();
		\update_post_meta( $post->ID, '_activitypub_activity_type', 'Undo' );

		$this->assertEquals( 'Remove', $this->instance->test_get_event_type( $post, 'outbox' ) );
	}

	/**
	 * Test get_event_type for outbox Announce activity.
	 *
	 * @covers ::get_event_type
	 */
	public function test_get_event_type_outbox_announce() {
		$post = self::factory()->post->create_and_get();
		\update_post_meta( $post->ID, '_activitypub_activity_type', 'Announce' );

		$this->assertEquals( 'Add', $this->instance->test_get_event_type( $post, 'outbox' ) );
	}

	/**
	 * Test get_event_type for outbox Like activity.
	 *
	 * @covers ::get_event_type
	 */
	public function test_get_event_type_outbox_like() {
		$post = self::factory()->post->create_and_get();
		\update_post_meta( $post->ID, '_activitypub_activity_type', 'Like' );

		$this->assertEquals( 'Add', $this->instance->test_get_event_type( $post, 'outbox' ) );
	}

	/**
	 * Test get_event_type defaults to Add for unknown types.
	 *
	 * @covers ::get_event_type
	 */
	public function test_get_event_type_outbox_unknown_defaults_to_add() {
		$post = self::factory()->post->create_and_get();
		\update_post_meta( $post->ID, '_activitypub_activity_type', 'Accept' );

		$this->assertEquals( 'Add', $this->instance->test_get_event_type( $post, 'outbox' ) );
	}

	/**
	 * Test get_event_type for inbox always returns Add.
	 *
	 * @covers ::get_event_type
	 */
	public function test_get_event_type_inbox_always_add() {
		$post = self::factory()->post->create_and_get();
		\update_post_meta( $post->ID, '_activitypub_activity_type', 'Delete' );

		$this->assertEquals( 'Add', $this->instance->test_get_event_type( $post, 'inbox' ) );
	}

	/**
	 * Test get_new_items returns items after since_id.
	 *
	 * @covers ::get_new_items
	 */
	public function test_get_new_items_returns_items_after_since_id() {
		$post_id = self::factory()->post->create(
			array(
				'post_author' => $this->user_id,
				'post_status' => 'publish',
			)
		);

		$outbox_id = add_to_outbox( \get_post( $post_id ), 'Create', $this->user_id );
		$this->assertIsInt( $outbox_id );

		// Items after since_id = 0 should include the new item.
		$items = $this->instance->test_get_new_items( $this->user_id, 'outbox', 0 );
		$this->assertNotEmpty( $items, 'Should return items when since_id is 0.' );

		// Items after the outbox ID should return nothing.
		$items = $this->instance->test_get_new_items( $this->user_id, 'outbox', $outbox_id );
		$this->assertEmpty( $items, 'Should return no items when since_id matches latest.' );
	}

	/**
	 * Test get_new_items sees an item another request wrote after the same query ran in this one.
	 *
	 * The stream request runs for minutes, so the query must not come from its own cache.
	 *
	 * @covers ::get_new_items
	 */
	public function test_get_new_items_sees_items_written_by_another_request() {
		global $wpdb;

		$post_id   = self::factory()->post->create( array( 'post_author' => $this->user_id ) );
		$outbox_id = add_to_outbox( \get_post( $post_id ), 'Create', $this->user_id );
		$this->assertIsInt( $outbox_id );

		$this->assertEmpty( $this->instance->test_get_new_items( $this->user_id, 'outbox', $outbox_id ) );

		// Another request adds an outbox item, behind this request's cache.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $outbox_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		unset( $row['ID'] );
		$row['guid'] .= '-another-request';
		$wpdb->insert( $wpdb->posts, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$new_id = (int) $wpdb->insert_id;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->postmeta,
			array(
				'post_id'    => $new_id,
				'meta_key'   => '_activitypub_activity_actor', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => 'user', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		$items = $this->instance->test_get_new_items( $this->user_id, 'outbox', $outbox_id );

		$this->assertSame( array( $new_id ), \wp_list_pluck( $items, 'ID' ) );
	}

	/**
	 * Test get_latest_item_id returns correct ID.
	 *
	 * @covers ::get_latest_item_id
	 */
	public function test_get_latest_item_id() {
		$post_id   = self::factory()->post->create(
			array(
				'post_author' => $this->user_id,
				'post_status' => 'publish',
			)
		);
		$outbox_id = add_to_outbox( \get_post( $post_id ), 'Create', $this->user_id );

		$latest = $this->instance->test_get_latest_item_id( $this->user_id, 'outbox' );
		$this->assertEquals( $outbox_id, $latest, 'Should return the latest outbox item ID.' );
	}

	/**
	 * Test that the outbox stream only returns the requested actor's own items.
	 *
	 * Regression: the outbox query previously filtered solely by the shared actor
	 * *type* meta ('user'), so one author's stream emitted every author's outbox
	 * items. The query must be scoped to the requesting actor.
	 *
	 * @covers ::get_new_items
	 * @covers ::get_latest_item_id
	 */
	public function test_outbox_stream_is_scoped_to_owner() {
		$other_user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'ID', $other_user_id )->add_cap( 'activitypub' );

		$own_post   = self::factory()->post->create(
			array(
				'post_author' => $this->user_id,
				'post_status' => 'publish',
			)
		);
		$own_outbox = add_to_outbox( \get_post( $own_post ), 'Create', $this->user_id );

		// Created after the owner's item, so it has a higher ID and would be the global "latest".
		$other_post   = self::factory()->post->create(
			array(
				'post_author' => $other_user_id,
				'post_status' => 'publish',
			)
		);
		$other_outbox = add_to_outbox( \get_post( $other_post ), 'Create', $other_user_id );

		$ids = \wp_list_pluck( $this->instance->test_get_new_items( $this->user_id, 'outbox', 0 ), 'ID' );
		$this->assertContains( $own_outbox, $ids, 'Owner should see their own outbox item.' );
		$this->assertNotContains( $other_outbox, $ids, "Owner must not see another user's outbox item." );

		$latest = $this->instance->test_get_latest_item_id( $this->user_id, 'outbox' );
		$this->assertSame( $own_outbox, $latest, "Latest item must be the owner's, not a newer item from another user." );
	}

	/**
	 * Test get_event_type_map returns expected mappings.
	 *
	 * @covers ::get_event_type_map
	 */
	public function test_get_event_type_map() {
		$map = $this->instance::test_get_event_type_map();

		$this->assertIsArray( $map );
		$this->assertEquals( 'Add', $map['Create'] );
		$this->assertEquals( 'Add', $map['Announce'] );
		$this->assertEquals( 'Add', $map['Like'] );
		$this->assertEquals( 'Update', $map['Update'] );
		$this->assertEquals( 'Delete', $map['Delete'] );
		$this->assertEquals( 'Remove', $map['Undo'] );
	}

	/**
	 * Test get_stream_url format.
	 *
	 * @covers ::get_stream_url
	 */
	public function test_get_stream_url() {
		$outbox_url = $this->instance->get_stream_url( $this->user_id, 'outbox' );
		$inbox_url  = $this->instance->get_stream_url( $this->user_id, 'inbox' );

		$this->assertStringContainsString( sprintf( 'actors/%d/outbox/stream', $this->user_id ), $outbox_url );
		$this->assertStringContainsString( sprintf( 'actors/%d/inbox/stream', $this->user_id ), $inbox_url );
	}

	/**
	 * Test get_event_data returns activity data for valid outbox item.
	 *
	 * @covers ::get_event_data
	 */
	public function test_get_event_data_returns_data_for_valid_outbox_item() {
		$post_id   = self::factory()->post->create(
			array(
				'post_author' => $this->user_id,
				'post_status' => 'publish',
			)
		);
		$outbox_id = add_to_outbox( \get_post( $post_id ), 'Create', $this->user_id );

		$data = $this->instance->test_get_event_data( \get_post( $outbox_id ), 'outbox' );

		$this->assertIsArray( $data );
		$this->assertEquals( 'Create', $data['type'] );
	}

	/**
	 * Test get_event_data returns data for inbox item.
	 *
	 * @covers ::get_event_data
	 */
	public function test_get_event_data_returns_data_for_inbox_item() {
		$activity = array(
			'type'   => 'Create',
			'actor'  => 'https://example.com/users/test',
			'object' => array(
				'type'    => 'Note',
				'content' => 'Hello',
			),
		);

		$post_id = self::factory()->post->create(
			array(
				'post_content' => \wp_json_encode( $activity ),
				'post_type'    => 'ap_inbox',
				'post_status'  => 'publish',
			)
		);

		$data = $this->instance->test_get_event_data( \get_post( $post_id ), 'inbox' );

		$this->assertIsArray( $data );
		$this->assertEquals( 'Create', $data['type'] );
	}

	/**
	 * Test an inbox event does not disclose the blind audience the row stores for addressing.
	 *
	 * @covers ::get_event_data
	 */
	public function test_get_event_data_strips_the_blind_audience_of_an_inbox_item() {
		$activity = array(
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id'       => 'https://example.com/activities/1',
			'type'     => 'Create',
			'actor'    => 'https://example.com/users/test',
			'to'       => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'bto'      => array( 'https://example.com/users/hidden' ),
			'bcc'      => array( 'https://example.com/users/also-hidden' ),
			'object'   => array(
				'id'      => 'https://example.com/objects/1',
				'type'    => 'Note',
				'content' => 'Hello',
			),
		);

		$post_id = self::factory()->post->create(
			array(
				'post_content' => \wp_json_encode( $activity ),
				'post_type'    => 'ap_inbox',
				'post_status'  => 'publish',
			)
		);

		$data = $this->instance->test_get_event_data( \get_post( $post_id ), 'inbox' );

		$this->assertIsArray( $data );
		$this->assertArrayNotHasKey( 'bto', $data, 'The blind audience must not reach the stream.' );
		$this->assertArrayNotHasKey( 'bcc', $data, 'The blind audience must not reach the stream.' );
		$this->assertArrayNotHasKey( '@context', $data, 'The stream carries the context, not each event.' );
		$this->assertContains( 'https://www.w3.org/ns/activitystreams#Public', (array) $data['to'] );
	}

	/**
	 * Test get_event_data returns null for inbox item with invalid JSON.
	 *
	 * @covers ::get_event_data
	 */
	public function test_get_event_data_returns_null_for_invalid_inbox_json() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '',
				'post_type'    => 'ap_inbox',
				'post_status'  => 'publish',
			)
		);

		$data = $this->instance->test_get_event_data( \get_post( $post_id ), 'inbox' );
		$this->assertNull( $data, 'Should return null for empty inbox content.' );
	}

	/**
	 * Test authenticate_from_query_param ignores non-string values.
	 *
	 * @covers ::get_stream_permissions_check
	 */
	public function test_query_param_rejects_array_value() {
		$_GET['access_token'] = array( 'malicious' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// Should not set HTTP_AUTHORIZATION for array values.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Testing raw superglobal state.
		$original_auth = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? $_SERVER['HTTP_AUTHORIZATION'] : null;

		\add_filter( 'activitypub_oauth_check_permission', '__return_true' );
		$this->instance->get_stream_permissions_check( new \WP_REST_Request() );
		\remove_filter( 'activitypub_oauth_check_permission', '__return_true' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Testing raw superglobal state.
		$current_auth = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? $_SERVER['HTTP_AUTHORIZATION'] : null;
		$this->assertEquals( $original_auth, $current_auth, 'Should not inject Authorization header for array access_token.' );

		unset( $_GET['access_token'] );
	}

	/**
	 * Test that the query-param login leaves the Authorization header as it found it.
	 *
	 * @covers ::get_stream_permissions_check
	 */
	public function test_query_param_restores_authorization_header() {
		$client = Client::register(
			array(
				'name'          => 'Stream Client',
				'redirect_uris' => array( 'https://app.example/callback' ),
			)
		);
		$token  = Token::create( $this->user_id, $client['client_id'], array( Scope::READ ) );

		$_GET['access_token'] = $token['access_token']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		\add_filter( 'activitypub_oauth_check_permission', '__return_true' );

		// No header before: none after, but the token was accepted.
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->instance->get_stream_permissions_check( new \WP_REST_Request() );
		$this->assertArrayNotHasKey( 'HTTP_AUTHORIZATION', $_SERVER );
		$this->assertTrue( OAuth_Server::is_oauth_request(), 'The query-param token authenticates.' );

		// An existing header is put back.
		$this->set_oauth_current_token( null );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Basic dXNlcjpwYXNz';
		$this->instance->get_stream_permissions_check( new \WP_REST_Request() );
		$this->assertSame( 'Basic dXNlcjpwYXNz', $_SERVER['HTTP_AUTHORIZATION'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		\remove_filter( 'activitypub_oauth_check_permission', '__return_true' );
		unset( $_GET['access_token'], $_SERVER['HTTP_AUTHORIZATION'] );
	}

	/**
	 * Test that both collection streams require the read scope.
	 *
	 * @covers ::get_stream_permissions_check
	 */
	public function test_stream_requires_read_scope() {
		\wp_set_current_user( $this->user_id );

		foreach ( array( 'outbox', 'inbox' ) as $collection ) {
			$request = new \WP_REST_Request( 'GET', sprintf( '/%s/actors/%d/%s/stream', ACTIVITYPUB_REST_NAMESPACE, $this->user_id, $collection ) );
			$request->set_param( 'user_id', $this->user_id );

			$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::PUSH ), $this->user_id ) );
			$result = $this->instance->get_stream_permissions_check( $request );
			$this->assertWPError( $result, "A push-only token must not open the $collection stream." );
			$this->assertSame( 'activitypub_insufficient_scope', $result->get_error_code() );

			$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::READ ), $this->user_id ) );
			$this->assertTrue( $this->instance->get_stream_permissions_check( $request ), "A read token opens the $collection stream." );
		}
	}

	/**
	 * Test that every stream route asks for a place for an open stream.
	 *
	 * @covers ::get_stream_permissions_check
	 */
	public function test_every_stream_route_is_rate_limited() {
		\wp_set_current_user( $this->user_id );
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::READ ), $this->user_id ) );

		$no_streams = function ( $limit, $bucket ) {
			return 'stream' === $bucket ? 0 : $limit;
		};
		\add_filter( 'activitypub_rate_limit', $no_streams, 10, 2 );

		$checked = 0;

		foreach ( \rest_get_server()->get_routes() as $route => $handlers ) {
			if ( '/stream' !== \substr( $route, -7 ) ) {
				continue;
			}

			$request = new \WP_REST_Request( 'GET', $route );
			$request->set_param( 'user_id', $this->user_id );

			$result = \call_user_func( $handlers[0]['permission_callback'], $request );

			$this->assertWPError( $result, "$route must be rate limited." );
			$this->assertSame( 'activitypub_rate_limited', $result->get_error_code(), "$route must be rate limited." );
			++$checked;
		}

		\remove_filter( 'activitypub_rate_limit', $no_streams, 10 );

		// The outbox, the inbox and the proxy stream.
		$this->assertGreaterThanOrEqual( 3, $checked );
	}

	/**
	 * Test that the streams an account has open are counted, not how often one was opened.
	 *
	 * @covers ::get_stream_permissions_check
	 * @covers ::claim_stream
	 */
	public function test_only_open_streams_are_counted() {
		\wp_set_current_user( $this->user_id );
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::READ ), $this->user_id ) );

		$request = new \WP_REST_Request( 'GET', \sprintf( '/%s/actors/%d/outbox/stream', ACTIVITYPUB_REST_NAMESPACE, $this->user_id ) );
		$request->set_param( 'user_id', $this->user_id );

		// Only what the streams hook themselves runs when this test ends their requests below.
		\remove_all_actions( 'shutdown' );

		for ( $i = 1; $i <= 10; $i++ ) {
			$this->assertTrue( $this->instance->get_stream_permissions_check( $request ), "Stream $i gets a place." );
		}

		// A place is kept a little longer than a stream runs, so one that is never given back frees itself.
		if ( ! \wp_using_ext_object_cache() ) {
			$kept_until = (int) \get_option( \sprintf( '_transient_timeout_activitypub_stream_%d_0', $this->user_id ) );
			$this->assertGreaterThan( \time() + 5 * MINUTE_IN_SECONDS, $kept_until );
			$this->assertLessThanOrEqual( \time() + 7 * MINUTE_IN_SECONDS, $kept_until );
		}

		$refused = $this->instance->get_stream_permissions_check( $request );
		$this->assertWPError( $refused, 'The eleventh open stream is refused.' );
		$this->assertSame( 'activitypub_rate_limited', $refused->get_error_code() );
		$this->assertSame( 429, $refused->get_error_data()['status'] );
		$this->assertSame( 'https://w3id.org/fep/c180#rate-limit-exceeded', $refused->get_error_data()['type'] );

		// The requests end, and every stream gives its place back.
		\do_action( 'shutdown' );

		for ( $place = 0; $place < 10; $place++ ) {
			$this->assertFalse( \get_transient( \sprintf( 'activitypub_stream_%d_%d', $this->user_id, $place ) ), "Place $place is free again." );
		}

		// A request that may not open the stream takes no place.
		$request->set_param( 'user_id', $this->user_id + 1000 );
		$this->assertNotTrue( $this->instance->get_stream_permissions_check( $request ) );
		$this->assertFalse( \get_transient( \sprintf( 'activitypub_stream_%d_0', $this->user_id ) ) );
	}

	/**
	 * Test that the end of an event is found for every line end, and only there.
	 *
	 * The relay keeps the last four bytes it sent, so a line end split across two chunks is
	 * covered by the cases that start in the middle of one.
	 *
	 * @covers ::ends_event
	 */
	public function test_ends_event() {
		$cases = array(
			"x\n\n"    => true,
			"\r\n\r\n" => true,
			"x\r\r"    => true,
			"\n\r\n"   => true,
			"\r\n\n"   => true,
			"dd\n"     => false,
			"a\r\n"    => false,
			"{}\r"     => false,
			"\n\nev"   => false,
			'data'     => false,
		);

		foreach ( $cases as $bytes => $expected ) {
			$this->assertSame( $expected, $this->instance->test_ends_event( $bytes ), \wp_json_encode( $bytes ) );
		}
	}

	/**
	 * Get a stream that holds a response as another server sent it.
	 *
	 * @param string $response The bytes of the response.
	 *
	 * @return resource The stream, at its start.
	 */
	private function response_stream( $response ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$stream = \fopen( 'php://memory', 'w+' );
		\fwrite( $stream, $response );
		\rewind( $stream );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		return $stream;
	}

	/**
	 * Test that a complete response head gives its status and leaves the body to be relayed.
	 *
	 * @covers ::read_response_status
	 */
	public function test_read_response_status_leaves_the_body() {
		$stream = $this->response_stream( "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\nevent: Add\ndata: {}\n\n" );

		$this->assertSame( 200, $this->instance->test_read_response_status( $stream, 5 ) );
		$this->assertSame( "event: Add\n", \fgets( $stream ), 'The body starts right after the head.' );

		$this->assertSame( 404, $this->instance->test_read_response_status( $this->response_stream( "HTTP/1.1 404 Not Found\n\n" ), 5 ) );
	}

	/**
	 * Test that a response head over 16 KB, or one that ends early, gives no status.
	 *
	 * @covers ::read_response_status
	 */
	public function test_read_response_status_rejects_an_oversized_or_cut_head() {
		$oversized = "HTTP/1.1 200 OK\r\n" . \str_repeat( "X-Filler: 0123456789\r\n", 1000 ) . "\r\n";

		$this->assertSame( 0, $this->instance->test_read_response_status( $this->response_stream( $oversized ), 5 ) );
		$this->assertSame( 0, $this->instance->test_read_response_status( $this->response_stream( "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n" ), 5 ) );
	}

	/**
	 * Test that a response head that keeps arriving slowly is given up at the deadline.
	 *
	 * @covers ::read_response_status
	 */
	public function test_read_response_status_stops_at_the_deadline() {
		if ( ! \function_exists( 'proc_open' ) || ! \function_exists( 'stream_socket_server' ) ) {
			$this->markTestSkipped( 'Needs proc_open() and a local socket.' );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions
		$server  = \stream_socket_server( 'tcp://127.0.0.1:0' );
		$address = \stream_socket_get_name( $server, false );

		// A remote that sends one more byte of the head every 0.2 seconds for ten seconds.
		$remote = \proc_open(
			array( PHP_BINARY, '-r', \sprintf( '$c = stream_socket_client( "tcp://%s" ); fwrite( $c, "HTTP/1.1 200 OK\r\nX: " ); for ( $i = 0; $i < 50; $i++ ) { usleep( 200000 ); fwrite( $c, "x" ); }', $address ) ),
			array(),
			$pipes
		);

		$connection = \stream_socket_accept( $server, 5 );
		$this->assertIsResource( $connection, 'The remote connects.' );

		$start  = \microtime( true );
		$status = $this->instance->test_read_response_status( $connection, 1 );

		\proc_terminate( $remote );
		\proc_close( $remote );
		\fclose( $connection );
		\fclose( $server );
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions

		$this->assertSame( 0, $status );
		// The remote keeps sending for ten seconds; the read has to end soon after its one second.
		$this->assertLessThan( 2.5, \microtime( true ) - $start, 'The head is given up at the deadline, not when the remote stops.' );
	}

	/**
	 * Clear any OAuth session this class established.
	 */
	public function tear_down() {
		$this->set_oauth_current_token( null );

		parent::tear_down();
	}
}
