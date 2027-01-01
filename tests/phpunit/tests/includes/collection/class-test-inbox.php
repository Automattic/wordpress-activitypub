<?php
/**
 * Test file for Inbox collection.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Collection;

use Activitypub\Activity\Activity;
use Activitypub\Activity\Base_Object;
use Activitypub\Collection\Inbox;
use Activitypub\Post_Types;
use Activitypub\Tests\Uri_Test_Cases;

use function Activitypub\get_id_hash;

/**
 * Test class for Inbox collection.
 *
 * @coversDefaultClass \Activitypub\Collection\Inbox
 */
class Test_Inbox extends \WP_UnitTestCase {
	use Uri_Test_Cases;

	/**
	 * Set up the test environment.
	 */
	public function set_up() {
		parent::set_up();

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
	}

	/**
	 * An activity ID containing special characters must be found after saving.
	 *
	 * Every WordPress peer federates activity IDs of the form `?post_type=ap_outbox&p=123`,
	 * so the round trip has to survive the escaping WordPress applies to the GUID column.
	 * Without it, redelivered activities are stored twice and an Undo cannot find its target.
	 *
	 * @covers ::add
	 * @covers ::get_by_guid
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 * @param string $activity_id Original activity ID.
	 */
	public function test_get_by_guid_with_special_characters( $activity_id ) {
		$activity = new Activity();
		$activity->set_id( $activity_id );
		$activity->set_type( 'Like' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );
		$activity->set_object( 'https://remote.example.com/objects/456' );

		$inbox_id = Inbox::add( $activity, 1 );
		$this->assertIsInt( $inbox_id );

		$found = Inbox::get_by_guid( $activity_id );

		$this->assertInstanceOf( 'WP_Post', $found, 'The original activity ID must find the saved inbox item.' );
		$this->assertSame( $inbox_id, $found->ID );

		// An update wrote the guid back in its esc_url() form.
		$this->with_rewritten_guid(
			static function () use ( $inbox_id ): void {
				\wp_update_post(
					array(
						'ID'         => $inbox_id,
						'post_title' => 'Updated',
					)
				);
			}
		);
		$found = Inbox::get_by_guid( $activity_id );
		$this->assertInstanceOf( 'WP_Post', $found, 'The inbox item must still be found after an update.' );
		$this->assertSame( $inbox_id, $found->ID );

		// An update in wp-admin also runs it through wp_kses_data().
		$this->with_admin_guid_filters(
			static function () use ( $inbox_id ): void {
				\wp_update_post(
					array(
						'ID'         => $inbox_id,
						'post_title' => 'Updated in wp-admin',
					)
				);
			}
		);
		$found = Inbox::get_by_guid( $activity_id );
		$this->assertInstanceOf( 'WP_Post', $found, 'The inbox item must still be found after an update in wp-admin.' );
		$this->assertSame( $inbox_id, $found->ID );
		$primary = Inbox::deduplicate( $activity_id );
		$this->assertInstanceOf( 'WP_Post', $primary, 'Deduplication must find the item after an update in wp-admin.' );
		$this->assertSame( $inbox_id, $primary->ID );
	}

	/**
	 * Inbox items saved by older releases must still be found by their original ID.
	 *
	 * Releases before #3612 saved the raw ID, and #3612 saved it through `esc_url()`;
	 * the save filters then stored `&amp;` and `&#038;` respectively.
	 *
	 * @covers ::get_by_guid
	 * @covers ::deduplicate
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 * @param string $uri Original activity ID.
	 */
	public function test_get_by_guid_finds_legacy_guids( $uri ) {
		global $wpdb;

		$activity = new Activity();
		$activity->set_id( $uri );
		$activity->set_type( 'Like' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );
		$activity->set_object( 'https://remote.example.com/objects/456' );

		$inbox_id = Inbox::add( $activity, 1 );
		$this->assertIsInt( $inbox_id );

		$legacy_guids = array(
			'esc_url' => \esc_url( $uri ),
			'raw'     => \wp_unslash( \sanitize_post_field( 'guid', $uri, 0, 'db' ) ),
		);

		foreach ( $legacy_guids as $label => $legacy_guid ) {
			$wpdb->update( $wpdb->posts, array( 'guid' => $legacy_guid ), array( 'ID' => $inbox_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			\clean_post_cache( $inbox_id );

			$found = Inbox::get_by_guid( $uri );
			$this->assertInstanceOf( 'WP_Post', $found, "A {$label} GUID saved by an older release must be found." );
			$this->assertSame( $inbox_id, $found->ID );

			$primary = Inbox::deduplicate( $uri );
			$this->assertInstanceOf( 'WP_Post', $primary, "Deduplication must find a {$label} GUID saved by an older release." );
			$this->assertSame( $inbox_id, $primary->ID );
		}
	}

	/**
	 * Deduplication must find an activity after saving its original ID.
	 *
	 * @covers ::deduplicate
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 * @param string $uri Original activity ID.
	 */
	public function test_deduplicate_with_special_characters( $uri ) {
		$activity = new Activity();
		$activity->set_id( $uri );
		$activity->set_type( 'Like' );
		$activity->set_actor( 'https://example.com/actor' );
		$activity->set_object( 'https://example.com/object' );
		$post_id = Inbox::add( $activity, 1 );
		$this->assertIsInt( $post_id );
		$found = Inbox::deduplicate( $uri );
		$this->assertInstanceOf( 'WP_Post', $found );
		$this->assertSame( $post_id, $found->ID );
	}

	/**
	 * Undoing an interaction whose activity ID contains an ampersand must find its comment.
	 *
	 * The comment records the activity ID as sent over the wire, while the inbox item records it
	 * as WordPress escapes a GUID, so the two only match once the stored value is decoded again.
	 *
	 * @covers ::undo
	 */
	public function test_undo_with_ampersand_in_activity_id() {
		$activity_id = 'https://remote.example.com/?post_type=ap_outbox&p=555';
		$actor       = 'https://remote.example.com/users/testuser';

		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create() ) );
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		\add_comment_meta( $comment_id, 'source_id', \esc_url_raw( $activity_id ) );

		$activity = new Activity();
		$activity->set_id( $activity_id );
		$activity->set_type( 'Like' );
		$activity->set_actor( $actor );
		$activity->set_object( 'https://remote.example.com/objects/456' );

		$this->assertIsInt( Inbox::add( $activity, 1 ) );

		$result = Inbox::undo( $activity_id, $actor );

		$this->assertNotWPError( $result, 'Undo must find the comment behind an activity ID containing an ampersand.' );
		$this->assertNull( \get_comment( $comment_id ), 'The comment should be deleted.' );
	}

	/**
	 * An item without a recorded actor can only be undone from the host of its activity id.
	 *
	 * @covers ::undo
	 */
	public function test_undo_without_stored_actor_requires_same_host() {
		$activity_id = 'https://remote.example.com/activities/legacy-like';

		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create() ) );
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		\add_comment_meta( $comment_id, 'source_id', $activity_id );

		$activity = new Activity();
		$activity->set_id( $activity_id );
		$activity->set_type( 'Like' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );
		$activity->set_object( 'https://remote.example.com/objects/456' );

		$inbox_id = Inbox::add( $activity, 1 );
		$this->assertIsInt( $inbox_id );

		// As for items stored before the actor was recorded.
		\delete_post_meta( $inbox_id, '_activitypub_activity_remote_actor' );

		$result = Inbox::undo( $activity_id, 'https://attacker.example/users/evil' );
		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_inbox_undo_forbidden', $result->get_error_code() );
		$this->assertNotNull( \get_comment( $comment_id ), 'The comment should survive a foreign Undo.' );

		$this->assertNotWPError( Inbox::undo( $activity_id, 'https://remote.example.com/users/testuser' ) );
		$this->assertNull( \get_comment( $comment_id ), 'The comment should be deleted.' );
	}

	/**
	 * An inbox item is only found by its exact ID.
	 *
	 * @covers ::get_by_guid
	 * @covers ::deduplicate
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_get_by_guid_matches_exact_id( $stored, $requested ) {
		$inbox_id = Inbox::add( $this->like_activity( $stored, 'https://remote.example.com/users/testuser' ), 1 );
		$this->assertIsInt( $inbox_id );

		$this->assertWPError( Inbox::get_by_guid( $requested ) );
		$this->assertFalse( Inbox::deduplicate( $requested ) );

		// The other host's own activity is stored separately and both stay.
		$other_id = Inbox::add( $this->like_activity( $requested, 'https://remote.example.com/users/testuser' ), 1 );
		$this->assertIsInt( $other_id );
		$this->assertNotSame( $inbox_id, $other_id );

		$this->assertSame( $other_id, Inbox::get_by_guid( $requested )->ID );
		$this->assertSame( $other_id, Inbox::deduplicate( $requested )->ID );
		$this->assertSame( $inbox_id, Inbox::get_by_guid( $stored )->ID );
		$this->assertNotNull( \get_post( $inbox_id ), 'Deduplication must not delete the item of the other host.' );
	}

	/**
	 * Undoing an activity only removes the comment stored under its exact ID.
	 *
	 * @covers ::undo
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_undo_removes_comment_with_exact_id( $stored, $requested ) {
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create() ) );
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		\add_comment_meta( $comment_id, 'source_id', \esc_url_raw( $stored ) );

		$actor = \sprintf( 'https://%s/users/testuser', \wp_parse_url( $requested, PHP_URL_HOST ) );
		$this->assertIsInt( Inbox::add( $this->like_activity( $requested, $actor ), 1 ) );

		$result = Inbox::undo( $requested, $actor );
		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_inbox_undo_comment_not_found', $result->get_error_code() );
		$this->assertNotNull( \get_comment( $comment_id ) );

		// The other host's own comment is the one removed.
		$other_id = self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create() ) );
		\add_comment_meta( $other_id, 'protocol', 'activitypub' );
		\add_comment_meta( $other_id, 'source_id', \esc_url_raw( $requested ) );

		$this->assertNotWPError( Inbox::undo( $requested, $actor ) );
		$this->assertNull( \get_comment( $other_id ) );
		$this->assertNotNull( \get_comment( $comment_id ) );
	}

	/**
	 * Undoing an activity never removes a comment that was not received over ActivityPub.
	 *
	 * @covers ::undo
	 */
	public function test_undo_ignores_comments_that_were_not_received() {
		// Stored the way the Mastodon importer stores a self-reply: only the ID it had on the other server.
		$source_id  = 'https://old.example/users/author/statuses/1';
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create() ) );
		\add_comment_meta( $comment_id, 'source_id', $source_id );

		$actor = 'https://old.example/users/other';
		$this->assertIsInt( Inbox::add( $this->like_activity( $source_id, $actor ), 1 ) );

		$result = Inbox::undo( $source_id, $actor );
		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_inbox_undo_comment_not_found', $result->get_error_code() );
		$this->assertNotNull( \get_comment( $comment_id ) );
	}

	/**
	 * Build a Like activity.
	 *
	 * @param string $id    The activity ID.
	 * @param string $actor The actor.
	 *
	 * @return Activity The activity.
	 */
	private function like_activity( $id, $actor ) {
		$activity = new Activity();
		$activity->set_id( $id );
		$activity->set_type( 'Like' );
		$activity->set_actor( $actor );
		$activity->set_object( 'https://remote.example.com/objects/456' );

		return $activity;
	}

	/**
	 * Undoing a Dislike deletes its comment.
	 *
	 * @covers ::undo
	 */
	public function test_undo_dislike_deletes_comment() {
		$activity_id = 'https://lemmy.example/activities/dislike/1';
		$actor       = 'https://lemmy.example/u/remote';

		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::factory()->post->create(),
				'comment_type'    => 'dislike',
			)
		);
		\add_comment_meta( $comment_id, 'source_id', \esc_url_raw( $activity_id ) );
		// Only a comment that was received is removed by an activity.
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );

		$activity = new Activity();
		$activity->set_id( $activity_id );
		$activity->set_type( 'Dislike' );
		$activity->set_actor( $actor );
		$activity->set_object( 'https://example.org/?p=1' );

		$this->assertIsInt( Inbox::add( $activity, 1 ) );

		$result = Inbox::undo( $activity_id, $actor );

		$this->assertNotWPError( $result );
		$this->assertNull( \get_comment( $comment_id ) );
	}

	/**
	 * Test adding an activity to the inbox and verify post meta is set correctly.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_post_meta() {
		// Create a test activity.
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/123' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/456' );
		$object->set_type( 'Note' );
		$object->set_content( 'Test content for inbox' );
		$activity->set_object( $object );

		$user_id = 1;

		// Add activity to inbox.
		$inbox_id = Inbox::add( $activity, $user_id );

		$this->assertIsInt( $inbox_id );
		$this->assertGreaterThan( 0, $inbox_id );

		// Verify the post was created.
		$post = \get_post( $inbox_id );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( Inbox::POST_TYPE, $post->post_type );
		$this->assertEquals( 'publish', $post->post_status );

		// Test _activitypub_object_id meta.
		$object_id_meta = \get_post_meta( $inbox_id, '_activitypub_object_id', true );
		$this->assertEquals( 'https://remote.example.com/objects/456', $object_id_meta );

		// Test _activitypub_activity_type meta.
		$activity_type_meta = \get_post_meta( $inbox_id, '_activitypub_activity_type', true );
		$this->assertEquals( 'Create', $activity_type_meta );

		// Test _activitypub_user_id meta.
		$user_id_meta = \get_post_meta( $inbox_id, '_activitypub_user_id', true );
		$this->assertEquals( $user_id, $user_id_meta );

		// Test _activitypub_activity_remote_actor meta.
		$remote_actor_meta = \get_post_meta( $inbox_id, '_activitypub_activity_remote_actor', true );
		$this->assertEquals( 'https://remote.example.com/users/testuser', $remote_actor_meta );

		// Activities with no recipients are treated as private per spec.
		$visibility_meta = \get_post_meta( $inbox_id, 'activitypub_content_visibility', true );
		$this->assertEquals( ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE, $visibility_meta );
	}

	/**
	 * Test that the blind audience (`bto`/`bcc`) is persisted to the database when
	 * a remote activity is stored in the inbox.
	 *
	 * @covers ::add
	 */
	public function test_add_persists_blind_audience() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/blind' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );
		$activity->set_to( array( 'https://www.w3.org/ns/activitystreams#Public' ) );
		$activity->set_bto( array( 'https://remote.example.com/users/secret' ) );
		$activity->set_bcc( array( 'https://remote.example.com/users/hidden' ) );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/blind' );
		$object->set_type( 'Note' );
		$object->set_content( 'Blind-addressed note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, 1 );

		$this->assertIsInt( $inbox_id );

		$stored = \json_decode( \get_post( $inbox_id )->post_content, true );

		$this->assertSame( array( 'https://remote.example.com/users/secret' ), $stored['bto'], 'bto persisted to DB' );
		$this->assertSame( array( 'https://remote.example.com/users/hidden' ), $stored['bcc'], 'bcc persisted to DB' );
	}

	/**
	 * Test adding a private activity to the inbox.
	 *
	 * @covers ::add
	 */
	public function test_add_private_activity() {
		// Create a private activity (no 'to' or 'cc' with public collection).
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/private123' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );
		$activity->set_to( array( 'https://example.com/users/1' ) );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/private456' );
		$object->set_type( 'Note' );
		$object->set_content( 'Private test content' );
		$activity->set_object( $object );

		$user_id = 1;

		// Add activity to inbox.
		$inbox_id = Inbox::add( $activity, $user_id );

		$this->assertIsInt( $inbox_id );

		// Test visibility is set to private.
		$visibility_meta = \get_post_meta( $inbox_id, 'activitypub_content_visibility', true );
		$this->assertEquals( ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE, $visibility_meta );
	}

	/**
	 * Test adding different activity types to verify meta validation.
	 *
	 * @covers ::add
	 * @dataProvider activity_type_provider
	 *
	 * @param string $activity_type The activity type to test.
	 */
	public function test_add_different_activity_types( $activity_type ) {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/' . strtolower( $activity_type ) );
		$activity->set_type( $activity_type );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/test' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, 1 );

		$this->assertIsInt( $inbox_id );

		// Verify activity type meta is set correctly.
		$activity_type_meta = \get_post_meta( $inbox_id, '_activitypub_activity_type', true );
		$this->assertEquals( $activity_type, $activity_type_meta );
	}

	/**
	 * Data provider for different activity types.
	 *
	 * @return array
	 */
	public function activity_type_provider() {
		return array(
			array( 'Create' ),
			array( 'Update' ),
			array( 'Delete' ),
			array( 'Follow' ),
			array( 'Accept' ),
			array( 'Reject' ),
			array( 'Undo' ),
			array( 'Like' ),
			array( 'Announce' ),
		);
	}

	/**
	 * Test adding activity with different user types.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_different_user_types() {
		// Test with blog user (user ID 0).
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/blog-test' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/blog-test' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, 0 );

		$this->assertIsInt( $inbox_id );

		// Verify user_id meta for blog user.
		$user_id_meta = \get_post_meta( $inbox_id, '_activitypub_user_id', true );
		$this->assertEquals( 0, $user_id_meta );
	}

	/**
	 * Test duplicate activity prevention.
	 *
	 * @covers ::add
	 */
	public function test_duplicate_activity_prevention() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/duplicate-test' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/duplicate-test' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		// Add activity first time.
		$inbox_id1 = Inbox::add( $activity, 1 );
		$this->assertIsInt( $inbox_id1 );

		// Try to add the same activity again.
		$inbox_id2 = Inbox::add( $activity, 1 );
		$this->assertEquals( $inbox_id1, $inbox_id2 );
	}

	/**
	 * Test post meta registration exists.
	 */
	public function test_post_meta_registration() {
		Post_Types::register_inbox_post_type();

		// Verify that post meta is registered for inbox post type.
		$registered_meta = \get_registered_meta_keys( 'post', Inbox::POST_TYPE );

		$this->assertArrayHasKey( '_activitypub_object_id', $registered_meta );
		$this->assertArrayHasKey( '_activitypub_activity_type', $registered_meta );
		$this->assertArrayHasKey( '_activitypub_activity_remote_actor', $registered_meta );
		$this->assertArrayHasKey( 'activitypub_content_visibility', $registered_meta );

		// Verify meta field properties.
		$object_id_meta = $registered_meta['_activitypub_object_id'];
		$this->assertEquals( 'string', $object_id_meta['type'] );
		$this->assertTrue( $object_id_meta['single'] );

		$activity_type_meta = $registered_meta['_activitypub_activity_type'];
		$this->assertEquals( 'string', $activity_type_meta['type'] );
		$this->assertTrue( $activity_type_meta['single'] );
		$this->assertTrue( $activity_type_meta['show_in_rest'] );

		$visibility_meta = $registered_meta['activitypub_content_visibility'];
		$this->assertEquals( 'string', $visibility_meta['type'] );
		$this->assertTrue( $visibility_meta['single'] );
		$this->assertTrue( $visibility_meta['show_in_rest'] );
	}

	/**
	 * Test meta sanitization callbacks.
	 */
	public function test_meta_sanitization() {
		// Test activity type sanitization.
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/sanitize-test' );
		$activity->set_type( 'create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/sanitize-test' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, 1 );

		// Verify activity type is properly capitalized.
		$activity_type_meta = \get_post_meta( $inbox_id, '_activitypub_activity_type', true );
		$this->assertEquals( 'Create', $activity_type_meta );
	}

	/**
	 * Test adding the same activity for multiple users.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_for_multiple_users() {
		// Create a test activity that will be received by multiple users.
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/multi-user-test' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/multi-user-test' );
		$object->set_type( 'Note' );
		$object->set_content( 'Test content for multiple users' );
		$activity->set_object( $object );

		// Add activity for first user.
		$inbox_id_1 = Inbox::add( $activity, 1 );
		$this->assertIsInt( $inbox_id_1 );
		$this->assertGreaterThan( 0, $inbox_id_1 );

		// Verify first user is in metadata.
		$user_ids = \get_post_meta( $inbox_id_1, '_activitypub_user_id', false );
		$this->assertIsArray( $user_ids );
		$this->assertContains( '1', $user_ids );
		$this->assertCount( 1, $user_ids );

		// Add the same activity for second user.
		$inbox_id_2 = Inbox::add( $activity, 2 );
		$this->assertEquals( $inbox_id_1, $inbox_id_2, 'Should return the same inbox item ID' );

		// Verify both users are now in metadata.
		$user_ids = \get_post_meta( $inbox_id_1, '_activitypub_user_id', false );
		$this->assertIsArray( $user_ids );
		$this->assertCount( 2, $user_ids );
		$this->assertContains( '1', $user_ids );
		$this->assertContains( '2', $user_ids );

		// Add the same activity for third user.
		$inbox_id_3 = Inbox::add( $activity, 3 );
		$this->assertEquals( $inbox_id_1, $inbox_id_3, 'Should return the same inbox item ID' );

		// Verify all three users are in metadata.
		$user_ids = \get_post_meta( $inbox_id_1, '_activitypub_user_id', false );
		$this->assertIsArray( $user_ids );
		$this->assertCount( 3, $user_ids );
		$this->assertContains( '1', $user_ids );
		$this->assertContains( '2', $user_ids );
		$this->assertContains( '3', $user_ids );

		// Try adding for user 1 again (should not duplicate).
		$inbox_id_4 = Inbox::add( $activity, 1 );
		$this->assertEquals( $inbox_id_1, $inbox_id_4, 'Should return the same inbox item ID' );

		// Verify still only three unique users.
		$user_ids = \get_post_meta( $inbox_id_1, '_activitypub_user_id', false );
		$this->assertCount( 3, $user_ids, 'Should not duplicate user_id' );
	}

	/**
	 * Test adding activity with array of recipients.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_array_of_recipients() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/array-recipients' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/array-recipients' );
		$object->set_type( 'Note' );
		$object->set_content( 'Test content for array of recipients' );
		$activity->set_object( $object );

		// Add activity with multiple recipients at once.
		$inbox_id = Inbox::add( $activity, array( 1, 2, 3, 0 ) );
		$this->assertIsInt( $inbox_id );

		// Verify all recipients are stored.
		$recipients = Inbox::get_recipients( $inbox_id );
		$this->assertIsArray( $recipients );
		$this->assertCount( 4, $recipients );
		$this->assertContains( 0, $recipients );
		$this->assertContains( 1, $recipients );
		$this->assertContains( 2, $recipients );
		$this->assertContains( 3, $recipients );
	}

	/**
	 * Test get_recipients function.
	 *
	 * @covers ::get_recipients
	 */
	public function test_get_recipients() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/get-recipients' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/get-recipients' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		// Add with multiple recipients.
		$inbox_id = Inbox::add( $activity, array( 1, 2, 0 ) );

		// Test get_recipients.
		$recipients = Inbox::get_recipients( $inbox_id );
		$this->assertIsArray( $recipients );
		$this->assertCount( 3, $recipients );
		$this->assertContains( 0, $recipients );
		$this->assertContains( 1, $recipients );
		$this->assertContains( 2, $recipients );
	}

	/**
	 * Test has_recipient function.
	 *
	 * @covers ::has_recipient
	 */
	public function test_has_recipient() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/has-recipient' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/has-recipient' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, array( 1, 2 ) );

		// Test has_recipient for existing recipients.
		$this->assertTrue( Inbox::has_recipient( $inbox_id, 1 ) );
		$this->assertTrue( Inbox::has_recipient( $inbox_id, 2 ) );

		// Test has_recipient for non-existing recipient.
		$this->assertFalse( Inbox::has_recipient( $inbox_id, 3 ) );
		$this->assertFalse( Inbox::has_recipient( $inbox_id, 0 ) );
	}

	/**
	 * Test add_recipient function.
	 *
	 * @covers ::add_recipient
	 */
	public function test_add_recipient() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/add-recipient' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/add-recipient' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, 1 );

		// Add new recipient.
		$result = Inbox::add_recipient( $inbox_id, 2 );
		$this->assertTrue( $result );
		$this->assertTrue( Inbox::has_recipient( $inbox_id, 2 ) );

		// Add blog user (ID 0).
		$result = Inbox::add_recipient( $inbox_id, 0 );
		$this->assertTrue( $result );
		$this->assertTrue( Inbox::has_recipient( $inbox_id, 0 ) );

		// Try adding duplicate recipient.
		$result = Inbox::add_recipient( $inbox_id, 1 );
		$this->assertTrue( $result, 'Should return true for duplicate (no-op)' );

		// Verify total count.
		$recipients = Inbox::get_recipients( $inbox_id );
		$this->assertCount( 3, $recipients );

		// Test invalid user ID (negative).
		$result = Inbox::add_recipient( $inbox_id, -1 );
		$this->assertFalse( $result, 'Should reject negative user ID' );
	}

	/**
	 * Test remove_recipient function.
	 *
	 * @covers ::remove_recipient
	 */
	public function test_remove_recipient() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/remove-recipient' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/remove-recipient' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, array( 0, 1, 2, 3 ) );

		// Remove a recipient.
		$result = Inbox::remove_recipient( $inbox_id, 2 );
		$this->assertTrue( $result );
		$this->assertFalse( Inbox::has_recipient( $inbox_id, 2 ) );

		// Remove blog user (ID 0).
		$result = Inbox::remove_recipient( $inbox_id, 0 );
		$this->assertTrue( $result );
		$this->assertFalse( Inbox::has_recipient( $inbox_id, 0 ) );

		// Verify remaining recipients.
		$recipients = Inbox::get_recipients( $inbox_id );
		$this->assertCount( 2, $recipients );
		$this->assertContains( 1, $recipients );
		$this->assertContains( 3, $recipients );

		// Test removing non-existent recipient.
		$result = Inbox::remove_recipient( $inbox_id, 99 );
		$this->assertFalse( $result, 'Should return false when removing non-existent recipient' );

		// Test invalid user ID (negative).
		$result = Inbox::remove_recipient( $inbox_id, -1 );
		$this->assertFalse( $result, 'Should reject negative user ID' );
	}

	/**
	 * Test get_by_guid_and_recipient function.
	 *
	 * @covers ::get_by_guid_and_recipient
	 */
	public function test_get_by_guid_and_recipient() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/guid-recipient' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/guid-recipient' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, array( 1, 2 ) );

		// Test with valid recipient.
		$post = Inbox::get_by_guid_and_recipient( 'https://remote.example.com/activities/guid-recipient', 1 );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( $inbox_id, $post->ID );

		// Test with another valid recipient.
		$post = Inbox::get_by_guid_and_recipient( 'https://remote.example.com/activities/guid-recipient', 2 );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( $inbox_id, $post->ID );

		// Test with non-recipient.
		$result = Inbox::get_by_guid_and_recipient( 'https://remote.example.com/activities/guid-recipient', 3 );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertEquals( 'activitypub_inbox_not_recipient', $result->get_error_code() );

		// Test with non-existent GUID.
		$result = Inbox::get_by_guid_and_recipient( 'https://remote.example.com/activities/non-existent', 1 );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertEquals( 'activitypub_inbox_item_not_found', $result->get_error_code() );
	}

	/**
	 * Test adding activity with empty recipients array.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_empty_recipients() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/empty-recipients' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/empty-recipients' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$result = Inbox::add( $activity, array() );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertEquals( 'activitypub_inbox_no_recipients', $result->get_error_code() );
	}

	/**
	 * Test adding activity with duplicate recipients in array.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_duplicate_recipients() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/dup-array' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/dup-array' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		// Add with duplicate recipients in array.
		$inbox_id = Inbox::add( $activity, array( 1, 2, 1, 3, 2 ) );
		$this->assertIsInt( $inbox_id );

		// Verify recipients are deduplicated.
		$recipients = Inbox::get_recipients( $inbox_id );
		$this->assertCount( 3, $recipients );
		$this->assertContains( 1, $recipients );
		$this->assertContains( 2, $recipients );
		$this->assertContains( 3, $recipients );
	}

	/**
	 * Test add_recipients function.
	 *
	 * @covers ::add_recipients
	 */
	public function test_add_recipients() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/add-recipients' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/add-recipients' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, 1 );

		// Add multiple recipients at once.
		Inbox::add_recipients( $inbox_id, array( 2, 3, 4 ) );

		// Verify all recipients were added.
		$recipients = Inbox::get_recipients( $inbox_id );
		$this->assertCount( 4, $recipients );
		$this->assertContains( 1, $recipients );
		$this->assertContains( 2, $recipients );
		$this->assertContains( 3, $recipients );
		$this->assertContains( 4, $recipients );
	}

	/**
	 * Test deduplicate function with no duplicates.
	 *
	 * @covers ::deduplicate
	 */
	public function test_deduplicate_no_duplicates() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/single-item' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/single-item' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, 1 );

		// Deduplicate should return the same post.
		$result = Inbox::deduplicate( 'https://remote.example.com/activities/single-item' );
		$this->assertInstanceOf( 'WP_Post', $result );
		$this->assertEquals( $inbox_id, $result->ID );
	}

	/**
	 * Test deduplicate function with duplicates.
	 *
	 * @covers ::deduplicate
	 */
	public function test_deduplicate_with_duplicates() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/duplicate-guid' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/duplicate-guid' );
		$object->set_type( 'Note' );
		$activity->set_object( $object );

		// Manually create duplicate inbox posts with same GUID.
		$inbox_id_1 = \wp_insert_post(
			array(
				'post_type'    => Inbox::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => \wp_json_encode( $activity->to_array() ),
				'guid'         => 'https://remote.example.com/activities/duplicate-guid',
			)
		);
		\add_post_meta( $inbox_id_1, '_activitypub_user_id', 1 );
		\add_post_meta( $inbox_id_1, '_activitypub_user_id', 2 );

		$inbox_id_2 = \wp_insert_post(
			array(
				'post_type'    => Inbox::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => \wp_json_encode( $activity->to_array() ),
				'guid'         => 'https://remote.example.com/activities/duplicate-guid',
			)
		);
		\add_post_meta( $inbox_id_2, '_activitypub_user_id', 3 );
		\add_post_meta( $inbox_id_2, '_activitypub_user_id', 4 );

		$inbox_id_3 = \wp_insert_post(
			array(
				'post_type'    => Inbox::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => \wp_json_encode( $activity->to_array() ),
				'guid'         => 'https://remote.example.com/activities/duplicate-guid',
			)
		);
		\add_post_meta( $inbox_id_3, '_activitypub_user_id', 5 );

		// Run deduplication.
		$result = Inbox::deduplicate( 'https://remote.example.com/activities/duplicate-guid' );

		// Should return the first post.
		$this->assertInstanceOf( 'WP_Post', $result );
		$this->assertEquals( $inbox_id_1, $result->ID );

		// Verify all recipients were merged.
		$recipients = Inbox::get_recipients( $inbox_id_1 );
		$this->assertCount( 5, $recipients );
		$this->assertContains( 1, $recipients );
		$this->assertContains( 2, $recipients );
		$this->assertContains( 3, $recipients );
		$this->assertContains( 4, $recipients );
		$this->assertContains( 5, $recipients );

		// Verify duplicates were deleted.
		$this->assertNull( \get_post( $inbox_id_2 ) );
		$this->assertNull( \get_post( $inbox_id_3 ) );

		// Verify only one post exists with this GUID.
		$posts = \get_posts(
			array(
				'post_type'      => Inbox::POST_TYPE,
				'guid'           => 'https://remote.example.com/activities/duplicate-guid',
				'posts_per_page' => -1,
			)
		);
		$this->assertCount( 1, $posts );
	}

	/**
	 * Test deduplicate function with non-existent GUID.
	 *
	 * @covers ::deduplicate
	 */
	public function test_deduplicate_non_existent() {
		$result = Inbox::deduplicate( 'https://remote.example.com/activities/non-existent' );
		$this->assertFalse( $result );
	}

	/**
	 * Test that deduplicate only processes posts with matching GUID.
	 *
	 * This test verifies that deduplicate() properly filters by GUID and doesn't
	 * accidentally process all inbox posts.
	 *
	 * @covers ::deduplicate
	 */
	public function test_deduplicate_only_matches_specific_guid() {
		$activity1 = new Activity();
		$activity1->set_id( 'https://remote.example.com/activities/first-activity' );
		$activity1->set_type( 'Create' );
		$activity1->set_actor( 'https://remote.example.com/users/testuser' );

		$object1 = new Base_Object();
		$object1->set_id( 'https://remote.example.com/objects/first' );
		$object1->set_type( 'Note' );
		$activity1->set_object( $object1 );

		$activity2 = new Activity();
		$activity2->set_id( 'https://remote.example.com/activities/second-activity' );
		$activity2->set_type( 'Like' );
		$activity2->set_actor( 'https://remote.example.com/users/testuser' );
		$activity2->set_object( 'https://example.com/post/123' );

		// Create multiple posts with GUID 'first-activity' (duplicates).
		$inbox_id_1a = \wp_insert_post(
			array(
				'post_type'    => Inbox::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => \wp_json_encode( $activity1->to_array() ),
				'guid'         => 'https://remote.example.com/activities/first-activity',
			)
		);
		\add_post_meta( $inbox_id_1a, '_activitypub_user_id', 1 );

		$inbox_id_1b = \wp_insert_post(
			array(
				'post_type'    => Inbox::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => \wp_json_encode( $activity1->to_array() ),
				'guid'         => 'https://remote.example.com/activities/first-activity',
			)
		);
		\add_post_meta( $inbox_id_1b, '_activitypub_user_id', 2 );

		$inbox_id_1c = \wp_insert_post(
			array(
				'post_type'    => Inbox::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => \wp_json_encode( $activity1->to_array() ),
				'guid'         => 'https://remote.example.com/activities/first-activity',
			)
		);
		\add_post_meta( $inbox_id_1c, '_activitypub_user_id', 3 );

		// Create posts with DIFFERENT GUID 'second-activity' (should NOT be touched).
		$inbox_id_2a = \wp_insert_post(
			array(
				'post_type'    => Inbox::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => \wp_json_encode( $activity2->to_array() ),
				'guid'         => 'https://remote.example.com/activities/second-activity',
			)
		);
		\add_post_meta( $inbox_id_2a, '_activitypub_user_id', 4 );

		$inbox_id_2b = \wp_insert_post(
			array(
				'post_type'    => Inbox::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => \wp_json_encode( $activity2->to_array() ),
				'guid'         => 'https://remote.example.com/activities/second-activity',
			)
		);
		\add_post_meta( $inbox_id_2b, '_activitypub_user_id', 5 );

		// Run deduplication for first-activity only.
		$result = Inbox::deduplicate( 'https://remote.example.com/activities/first-activity' );

		// Verify correct post was returned.
		$this->assertInstanceOf( 'WP_Post', $result );
		$this->assertEquals( $inbox_id_1a, $result->ID, 'Should return the first (oldest) post with matching GUID' );

		// Verify recipients were merged from duplicates.
		$recipients = Inbox::get_recipients( $inbox_id_1a );
		$this->assertCount( 3, $recipients, 'Should have all recipients from first-activity duplicates' );
		$this->assertContains( 1, $recipients );
		$this->assertContains( 2, $recipients );
		$this->assertContains( 3, $recipients );

		// Verify duplicates of first-activity were deleted.
		$this->assertNull( \get_post( $inbox_id_1b ), 'Duplicate 1b should be deleted' );
		$this->assertNull( \get_post( $inbox_id_1c ), 'Duplicate 1c should be deleted' );

		// CRITICAL: Verify second-activity posts were NOT touched.
		$post_2a = \get_post( $inbox_id_2a );
		$post_2b = \get_post( $inbox_id_2b );
		$this->assertInstanceOf( 'WP_Post', $post_2a, 'second-activity post 2a should still exist' );
		$this->assertInstanceOf( 'WP_Post', $post_2b, 'second-activity post 2b should still exist' );

		// Verify second-activity posts still have only their original recipients.
		$recipients_2a = Inbox::get_recipients( $inbox_id_2a );
		$recipients_2b = Inbox::get_recipients( $inbox_id_2b );
		$this->assertCount( 1, $recipients_2a, 'second-activity 2a should have only its original recipient' );
		$this->assertCount( 1, $recipients_2b, 'second-activity 2b should have only its original recipient' );
		$this->assertContains( 4, $recipients_2a );
		$this->assertContains( 5, $recipients_2b );

		// Verify only one post exists with first-activity GUID.
		// Note: get_posts() doesn't support 'guid' parameter, so we use direct SQL query.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count_first = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $wpdb->posts WHERE guid=%s AND post_type=%s",
				\esc_url( 'https://remote.example.com/activities/first-activity' ),
				Inbox::POST_TYPE
			)
		);
		$this->assertEquals( 1, $count_first, 'Should have exactly one post with first-activity GUID' );

		// Verify two posts still exist with second-activity GUID.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count_second = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $wpdb->posts WHERE guid=%s AND post_type=%s",
				\esc_url( 'https://remote.example.com/activities/second-activity' ),
				Inbox::POST_TYPE
			)
		);
		$this->assertEquals( 2, $count_second, 'Should still have two posts with second-activity GUID (not deduplicated)' );
	}

	/**
	 * Test adding activity when object is an array.
	 *
	 * This test verifies that the inbox can handle activities where get_object()
	 * returns an array instead of an object, which can happen with certain
	 * ActivityPub implementations.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_array_object() {
		// Create an activity with an array as the object.
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/array-object' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		// Set object as an array (this can happen with certain implementations).
		$activity->set_object(
			array(
				'id'      => 'https://remote.example.com/objects/array-test',
				'type'    => 'Note',
				'content' => 'Test content',
			)
		);

		$user_id = 1;

		// Add activity to inbox - should not throw an error.
		$inbox_id = Inbox::add( $activity, $user_id );

		$this->assertIsInt( $inbox_id );
		$this->assertGreaterThan( 0, $inbox_id );

		// Verify the post was created with empty title (since array doesn't have get_name()).
		$post = \get_post( $inbox_id );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( Inbox::POST_TYPE, $post->post_type );

		// Post title should be "[Create] " (activity type with no object title).
		$this->assertStringStartsWith( '[Create]', $post->post_title );
	}

	/**
	 * Test adding Flag activity with array of URLs as object.
	 *
	 * This test verifies that the inbox can handle Flag activities (used for
	 * reporting content) where the object is an array of URLs, which is a
	 * real-world scenario from Mastodon moderation reports.
	 *
	 * @covers ::add
	 */
	public function test_add_flag_activity_with_url_array() {
		// Create a Flag activity similar to moderation reports.
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/flag-report' );
		$activity->set_type( 'Flag' );
		$activity->set_actor( 'https://remote.example.com/users/reporter' );
		$activity->set_content( '' ); // Flag activities often have empty content.

		// Set object as an array of URLs (actor being reported + content being reported).
		$activity->set_object(
			array(
				'https://example.org/users/reported-user',
				'https://example.org/posts/12345',
			)
		);

		$user_id = 1;

		// Add activity to inbox - should not throw an error despite array object.
		$inbox_id = Inbox::add( $activity, $user_id );

		$this->assertIsInt( $inbox_id );
		$this->assertGreaterThan( 0, $inbox_id );

		// Verify the post was created.
		$post = \get_post( $inbox_id );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( Inbox::POST_TYPE, $post->post_type );

		// Post title should be "[Flag] " (activity type with no object title from array).
		$this->assertStringStartsWith( '[Flag]', $post->post_title );
	}

	/**
	 * Test adding activity when object is null.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_null_object() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/null-object' );
		$activity->set_type( 'Delete' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );
		// Don't set any object - it will be null.

		$inbox_id = Inbox::add( $activity, 1 );

		$this->assertIsInt( $inbox_id );
		$this->assertGreaterThan( 0, $inbox_id );

		// Post title should be "[Delete] " with no object title.
		$post = \get_post( $inbox_id );
		$this->assertStringStartsWith( '[Delete]', $post->post_title );
	}

	/**
	 * Test adding activity when object is a string URL.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_string_object() {
		// Create a post to reference.
		$post_id  = self::factory()->post->create(
			array(
				'post_title'  => 'Referenced Post',
				'post_status' => 'publish',
			)
		);
		$post_url = \get_permalink( $post_id );

		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/string-object' );
		$activity->set_type( 'Like' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );
		$activity->set_object( $post_url ); // String URL.

		$inbox_id = Inbox::add( $activity, 1 );

		$this->assertIsInt( $inbox_id );

		// Post title should include the referenced post title.
		$post = \get_post( $inbox_id );
		$this->assertStringContainsString( 'Referenced Post', $post->post_title );
	}

	/**
	 * Test adding activity with object that has name property.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_object_name() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/object-name' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/named' );
		$object->set_type( 'Note' );
		$object->set_name( 'My Note Title' );
		$object->set_content( 'This is the content' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, 1 );

		$this->assertIsInt( $inbox_id );

		// Post title should include the object name.
		$post = \get_post( $inbox_id );
		$this->assertStringContainsString( 'My Note Title', $post->post_title );
	}

	/**
	 * Test adding activity with object that has content but no name.
	 *
	 * @covers ::add
	 */
	public function test_add_activity_with_object_content_no_name() {
		$activity = new Activity();
		$activity->set_id( 'https://remote.example.com/activities/object-content' );
		$activity->set_type( 'Create' );
		$activity->set_actor( 'https://remote.example.com/users/testuser' );

		$object = new Base_Object();
		$object->set_id( 'https://remote.example.com/objects/content-only' );
		$object->set_type( 'Note' );
		$object->set_content( 'This is the content without a name' );
		$activity->set_object( $object );

		$inbox_id = Inbox::add( $activity, 1 );

		$this->assertIsInt( $inbox_id );

		// Post title should include part of the content (since no name).
		$post = \get_post( $inbox_id );
		$this->assertStringContainsString( 'This is the content', $post->post_title );
	}

	/**
	 * Test adding Like activity with trailing slash in object URL.
	 *
	 * This test verifies that Like activities from Pixelfed and other platforms
	 * that include trailing slashes in object URLs are stored correctly in the inbox.
	 *
	 * @covers ::add
	 */
	public function test_add_like_activity_with_trailing_slash() {
		// Create a post to be liked.
		$post_id        = self::factory()->post->create(
			array(
				'post_title'   => 'Test Post for Like',
				'post_content' => 'Test content',
				'post_status'  => 'publish',
			)
		);
		$post_permalink = \get_permalink( $post_id );

		// Create a Like activity with trailing slash in object URL (as Pixelfed sends).
		$activity = new Activity();
		$activity->set_id( 'https://pixelfed.social/users/pfefferle#likes/30434186' );
		$activity->set_type( 'Like' );
		$activity->set_actor( 'https://pixelfed.social/users/pfefferle' );
		$activity->set_object( $post_permalink . '/' ); // Add trailing slash.

		$user_id = 1;

		// Add activity to inbox.
		$inbox_id = Inbox::add( $activity, $user_id );

		$this->assertIsInt( $inbox_id );
		$this->assertGreaterThan( 0, $inbox_id );

		// Verify the post was created.
		$post = \get_post( $inbox_id );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( Inbox::POST_TYPE, $post->post_type );

		// Test _activitypub_object_id meta - should preserve the trailing slash as-is.
		$object_id_meta = \get_post_meta( $inbox_id, '_activitypub_object_id', true );
		$this->assertEquals( $post_permalink . '/', $object_id_meta );

		// Test _activitypub_activity_type meta.
		$activity_type_meta = \get_post_meta( $inbox_id, '_activitypub_activity_type', true );
		$this->assertEquals( 'Like', $activity_type_meta );

		// Test _activitypub_user_id meta.
		$user_id_meta = \get_post_meta( $inbox_id, '_activitypub_user_id', true );
		$this->assertEquals( $user_id, $user_id_meta );

		// Test _activitypub_activity_remote_actor meta.
		$remote_actor_meta = \get_post_meta( $inbox_id, '_activitypub_activity_remote_actor', true );
		$this->assertEquals( 'https://pixelfed.social/users/pfefferle', $remote_actor_meta );
	}

	/**
	 * Test purge method with more than 200 posts.
	 *
	 * @covers ::purge
	 */
	public function test_purge_more_than_200_posts() {
		// Create 20 old posts (will be deleted).
		self::factory()->post->create_many(
			20,
			array(
				'post_type'   => Inbox::POST_TYPE,
				'post_status' => 'publish',
				'post_date'   => \gmdate( 'Y-m-d H:i:s', \strtotime( '-7 months' ) ),
			)
		);

		// Create 5 new posts (will be kept).
		self::factory()->post->create_many(
			5,
			array(
				'post_type'   => Inbox::POST_TYPE,
				'post_status' => 'publish',
				'post_date'   => \gmdate( 'Y-m-d H:i:s', \strtotime( '-1 month' ) ),
			)
		);

		// Mock the count to exceed the 200-post threshold.
		$wp_count_posts_callback = function ( $counts, $type ) {
			if ( Inbox::POST_TYPE === $type ) {
				$counts->publish = 225;
			}
			return $counts;
		};
		\add_filter( 'wp_count_posts', $wp_count_posts_callback, 10, 2 );

		$deleted = Inbox::purge( 180 );
		\wp_cache_delete( \_count_posts_cache_key( Inbox::POST_TYPE ), 'counts' );

		\remove_filter( 'wp_count_posts', $wp_count_posts_callback );

		// Assert that 20 old posts were deleted.
		$this->assertEquals( 20, $deleted );

		// Verify 5 new posts remain.
		$remaining = \get_posts(
			array(
				'post_type'   => Inbox::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		$this->assertCount( 5, $remaining );
	}

	/**
	 * Test purge method with 200 or fewer posts.
	 *
	 * @covers ::purge
	 */
	public function test_purge_200_or_fewer_posts() {
		// Create 20 old posts.
		self::factory()->post->create_many(
			20,
			array(
				'post_type'   => Inbox::POST_TYPE,
				'post_status' => 'publish',
				'post_date'   => \gmdate( 'Y-m-d H:i:s', \strtotime( '-1 year' ) ),
			)
		);

		$deleted = Inbox::purge( 180 );
		\wp_cache_delete( \_count_posts_cache_key( Inbox::POST_TYPE ), 'counts' );

		// Assert no posts were deleted (below threshold).
		$this->assertEquals( 0, $deleted );
		$this->assertEquals( 20, \wp_count_posts( Inbox::POST_TYPE )->publish );
	}

	/**
	 * Test purge method with different retention days.
	 *
	 * @covers ::purge
	 */
	public function test_purge_with_different_days() {
		// Create posts older than 60 days but newer than 30 days.
		self::factory()->post->create_many(
			10,
			array(
				'post_type'   => Inbox::POST_TYPE,
				'post_status' => 'publish',
				'post_date'   => \gmdate( 'Y-m-d H:i:s', \strtotime( '-45 days' ) ),
			)
		);

		// Mock the count to exceed threshold.
		$wp_count_posts_callback = function ( $counts, $type ) {
			if ( Inbox::POST_TYPE === $type ) {
				$counts->publish = 225;
			}
			return $counts;
		};
		\add_filter( 'wp_count_posts', $wp_count_posts_callback, 10, 2 );

		// Purge with 60 days retention - should not delete.
		$deleted = Inbox::purge( 60 );
		$this->assertEquals( 0, $deleted );

		// Purge with 30 days retention - should delete all.
		$deleted = Inbox::purge( 30 );
		\wp_cache_delete( \_count_posts_cache_key( Inbox::POST_TYPE ), 'counts' );

		\remove_filter( 'wp_count_posts', $wp_count_posts_callback );

		$this->assertEquals( 10, $deleted );
	}

	/**
	 * Test purge returns count of deleted items.
	 *
	 * @covers ::purge
	 */
	public function test_purge_returns_deleted_count() {
		// Create 15 old posts.
		self::factory()->post->create_many(
			15,
			array(
				'post_type'   => Inbox::POST_TYPE,
				'post_status' => 'publish',
				'post_date'   => \gmdate( 'Y-m-d H:i:s', \strtotime( '-1 year' ) ),
			)
		);

		// Mock the count to exceed threshold.
		$wp_count_posts_callback = function ( $counts, $type ) {
			if ( Inbox::POST_TYPE === $type ) {
				$counts->publish = 225;
			}
			return $counts;
		};
		\add_filter( 'wp_count_posts', $wp_count_posts_callback, 10, 2 );

		$deleted = Inbox::purge( 180 );

		\remove_filter( 'wp_count_posts', $wp_count_posts_callback );

		// Should return exact count of deleted posts.
		$this->assertEquals( 15, $deleted );
	}

	/**
	 * An inbox item is only found by its exact object ID.
	 *
	 * @covers ::get_by_type_and_object
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_get_by_type_and_object_matches_exact_id( $stored, $requested ) {
		$inbox_id = Inbox::add( $this->like_activity( 'https://remote.example.com/activities/quote-1', 'https://remote.example.com/users/testuser' ), 1 );
		\update_post_meta( $inbox_id, '_activitypub_activity_type', 'QuoteRequest' );
		\update_post_meta( $inbox_id, '_activitypub_object_id', $stored );

		$this->assertWPError( Inbox::get_by_type_and_object( 'QuoteRequest', $requested ) );

		// The other host's own item.
		$other_id = Inbox::add( $this->like_activity( 'https://remote.example.com/activities/quote-2', 'https://remote.example.com/users/testuser' ), 1 );
		\update_post_meta( $other_id, '_activitypub_activity_type', 'QuoteRequest' );
		\update_post_meta( $other_id, '_activitypub_object_id', $requested );

		$this->assertSame( $other_id, Inbox::get_by_type_and_object( 'QuoteRequest', $requested )->ID );
		$this->assertSame( $inbox_id, Inbox::get_by_type_and_object( 'QuoteRequest', $stored )->ID );
	}

	/**
	 * An inbox item stores the hash of its ID.
	 *
	 * @covers ::add
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 *
	 * @param string $uri The activity ID.
	 */
	public function test_add_stores_id_hash( $uri ) {
		$inbox_id = Inbox::add( $this->like_activity( $uri, 'https://remote.example.com/users/testuser' ), 1 );

		$this->assertSame( get_id_hash( $uri ), \get_post_field( 'post_name', $inbox_id ) );
	}

	/**
	 * Race duplicates of an inbox item: the post names the rows have before deduplication.
	 *
	 * @return array<string, array> Test cases: post name of the primary, post name of the duplicate ('hash' is the ID hash).
	 */
	public function duplicate_post_name_provider() {
		return array(
			'duplicate with suffix'  => array( 'hash', 'hash-2' ),
			'both with the hash'     => array( 'hash', 'hash' ),
			'primary with suffix'    => array( 'hash-2', 'hash' ),
			'primary without a hash' => array( 'legacy-item', 'hash' ),
		);
	}

	/**
	 * After deduplication the remaining inbox item has the plain hash of its ID.
	 *
	 * @covers ::deduplicate
	 * @dataProvider duplicate_post_name_provider
	 *
	 * @param string $primary_name   The post name of the primary.
	 * @param string $duplicate_name The post name of the duplicate.
	 */
	public function test_deduplicate_keeps_id_hash( $primary_name, $duplicate_name ) {
		global $wpdb;

		$id   = 'https://remote.example.com/activities/race';
		$hash = get_id_hash( $id );

		$primary_id   = Inbox::add( $this->like_activity( $id, 'https://remote.example.com/users/testuser' ), 1 );
		$duplicate_id = \wp_insert_post(
			array(
				'post_type'   => Inbox::POST_TYPE,
				'post_status' => 'publish',
				'guid'        => \esc_url_raw( $id ),
			)
		);
		\add_post_meta( $duplicate_id, '_activitypub_user_id', 2 );

		// The post names a race leaves, set directly as wp_unique_post_slug() would not give them.
		$names = array(
			$primary_id   => $primary_name,
			$duplicate_id => $duplicate_name,
		);
		foreach ( $names as $post_id => $name ) {
			$wpdb->update( $wpdb->posts, array( 'post_name' => \str_replace( 'hash', $hash, $name ) ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			\clean_post_cache( $post_id );
		}

		$primary = Inbox::deduplicate( $id );

		$this->assertSame( $primary_id, $primary->ID );
		$this->assertSame( $hash, $primary->post_name );
		$this->assertSame( $hash, \get_post_field( 'post_name', $primary_id, 'raw' ) );
		$this->assertNull( \get_post( $duplicate_id ) );
		$this->assertEqualsCanonicalizing( array( 1, 2 ), Inbox::get_recipients( $primary_id ) );
	}
}
