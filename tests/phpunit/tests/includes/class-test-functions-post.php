<?php
/**
 * Test file for Post Functions.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use function Activitypub\get_post_id;
use function Activitypub\get_post_url;
use function Activitypub\get_target_post_id;

/**
 * Test class for Post Functions.
 */
class Test_Functions_Post extends \WP_UnitTestCase {

	/**
	 * Restore rewrite state after the database options have been rolled back.
	 */
	public function tear_down() {
		parent::tear_down();
		self::flush_cache();
		$GLOBALS['wp_rewrite']->init();
	}

	/**
	 * Saved canonical URLs take precedence only for legacy IDs.
	 *
	 * @covers \Activitypub\get_post_id
	 * @covers \Activitypub\get_post_url
	 */
	public function test_get_post_id_uses_saved_canonical_url() {
		$this->set_permalink_structure( '/%postname%/' );
		$post_id = self::factory()->post->create( array( 'post_status' => 'private' ) );
		\update_option( 'activitypub_last_post_with_permalink_as_id', $post_id );
		$this->assertSame( \get_permalink( $post_id ), get_post_id( $post_id ) );

		$url = \home_url( '/previously-published/' );
		\update_post_meta( $post_id, '_activitypub_canonical_url', $url );
		$this->assertSame( $url, get_post_id( $post_id ) );
		$this->assertSame( $url, get_post_url( \get_post( $post_id ) ) );

		\update_option( 'activitypub_last_post_with_permalink_as_id', 0 );
		$this->assertSame( \add_query_arg( 'p', $post_id, \home_url( '/' ) ), get_post_id( $post_id ) );
		$this->assertSame( $url, get_post_url( \get_post( $post_id ) ) );
	}

	/**
	 * Attachments use saved URLs only while trashed, as before.
	 *
	 * @covers \Activitypub\get_post_url
	 */
	public function test_restored_attachment_uses_current_permalink() {
		$this->set_permalink_structure( '/%postname%/' );
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_name'   => 'original-attachment',
			)
		);
		$url     = \get_permalink( $post_id );
		\wp_trash_post( $post_id );
		$this->assertSame( $url, get_post_url( \get_post( $post_id ) ) );

		\wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'inherit',
			)
		);
		\wp_update_post(
			array(
				'ID'        => $post_id,
				'post_name' => 'restored-attachment',
			)
		);
		$this->assertNotSame( $url, \get_permalink( $post_id ) );
		$this->assertSame( \get_permalink( $post_id ), get_post_url( \get_post( $post_id ) ) );
	}

	/**
	 * A legacy draft without a saved URL retains its sample permalink.
	 *
	 * @covers \Activitypub\get_post_id
	 */
	public function test_get_post_id_preserves_draft_permalink() {
		$this->set_permalink_structure( '/%postname%/' );
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_name'   => 'legacy-draft',
			)
		);
		\update_option( 'activitypub_last_post_with_permalink_as_id', $post_id );
		$this->assertSame( \home_url( '/legacy-draft/' ), get_post_id( $post_id ) );
	}

	/**
	 * Test is_post_federated function.
	 *
	 * A post counts as federated only when its federation state is "federated"
	 * AND it currently still meets the public-queryability criteria (post type
	 * enabled, public status, allowed visibility, no password).
	 *
	 * @covers \Activitypub\is_post_federated
	 */
	public function test_is_post_federated() {
		// Federated and still publicly queryable.
		$federated_post_id = self::factory()->post->create();
		\update_post_meta( $federated_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );
		$this->assertTrue( \Activitypub\is_post_federated( $federated_post_id ), 'A federated, publicly queryable post is federated.' );

		// Never federated (no status), even though it is publicly queryable.
		$never_post_id = self::factory()->post->create();
		$this->assertFalse( \Activitypub\is_post_federated( $never_post_id ), 'A post that was never federated is not federated.' );

		// Federated but soft-deleted (status no longer "federated").
		$deleted_post_id = self::factory()->post->create();
		\update_post_meta( $deleted_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_DELETED );
		$this->assertFalse( \Activitypub\is_post_federated( $deleted_post_id ), 'A soft-deleted post is not federated.' );

		// Federated status, but visibility later switched to local — must not count as federated.
		$local_post_id = self::factory()->post->create();
		\update_post_meta( $local_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );
		\update_post_meta( $local_post_id, 'activitypub_content_visibility', ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL );
		$this->assertFalse( \Activitypub\is_post_federated( $local_post_id ), 'A federated post switched to local visibility is no longer federated.' );

		// Federated status, but post moved to a private status — must not count as federated.
		$private_post_id = self::factory()->post->create( array( 'post_status' => 'private' ) );
		\update_post_meta( $private_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );
		$this->assertFalse( \Activitypub\is_post_federated( $private_post_id ), 'A federated post moved to private status is no longer federated.' );

		// Federated status, but password-protected — must not count as federated.
		$password_post_id = self::factory()->post->create( array( 'post_password' => 'secret' ) );
		\update_post_meta( $password_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );
		$this->assertFalse( \Activitypub\is_post_federated( $password_post_id ), 'A federated but password-protected post is not federated.' );

		// Federated status, but post type no longer supports ActivityPub.
		\register_post_type( 'unsupported', array() );
		$unsupported_post_id = self::factory()->post->create( array( 'post_type' => 'unsupported' ) );
		\update_post_meta( $unsupported_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );
		$this->assertFalse( \Activitypub\is_post_federated( $unsupported_post_id ), 'A federated post on an unsupported post type is not federated.' );
		\unregister_post_type( 'unsupported' );

		// An integration can veto via the public-queryability filter.
		$filtered_post_id = self::factory()->post->create();
		\update_post_meta( $filtered_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );
		$this->assertTrue( \Activitypub\is_post_federated( $filtered_post_id ), 'Federated post is federated before filtering.' );
		\add_filter( 'activitypub_is_post_publicly_queryable', '__return_false' );
		try {
			$this->assertFalse( \Activitypub\is_post_federated( $filtered_post_id ), 'An integration filtering the post non-queryable makes it not federated.' );
		} finally {
			\remove_filter( 'activitypub_is_post_publicly_queryable', '__return_false' );
		}

		// Invalid input.
		$this->assertFalse( \Activitypub\is_post_federated( 0 ), 'An empty post is not federated.' );
	}

	/**
	 * Test is_post_disabled function.
	 *
	 * @covers \Activitypub\is_post_disabled
	 */
	public function test_is_post_disabled() {
		// Test standard public post.
		$public_post_id = self::factory()->post->create();
		$this->assertFalse( \Activitypub\is_post_disabled( $public_post_id ) );

		// Test local-only post.
		$local_post_id = self::factory()->post->create();
		add_post_meta( $local_post_id, 'activitypub_content_visibility', ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL );
		$this->assertTrue( \Activitypub\is_post_disabled( $local_post_id ) );

		// Test private post.
		$private_post_id = self::factory()->post->create(
			array(
				'post_status' => 'private',
			)
		);
		$this->assertTrue( \Activitypub\is_post_disabled( $private_post_id ) );

		// Test password protected post.
		$password_post_id = self::factory()->post->create(
			array(
				'post_password' => 'test123',
			)
		);
		$this->assertTrue( \Activitypub\is_post_disabled( $password_post_id ) );

		// Test unsupported post type.
		register_post_type( 'unsupported', array() );
		$unsupported_post_id = self::factory()->post->create(
			array(
				'post_type' => 'unsupported',
			)
		);
		$this->assertTrue( \Activitypub\is_post_disabled( $unsupported_post_id ) );
		unregister_post_type( 'unsupported' );

		// Test with filter.
		add_filter( 'activitypub_is_post_disabled', '__return_true' );
		$this->assertTrue( \Activitypub\is_post_disabled( $public_post_id ) );
		remove_filter( 'activitypub_is_post_disabled', '__return_true' );
	}

	/**
	 * Test is_post_disabled with non-public statuses.
	 *
	 * @covers \Activitypub\is_post_disabled
	 */
	public function test_is_post_disabled_non_public_statuses() {
		$draft_post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
			)
		);
		$this->assertTrue( \Activitypub\is_post_disabled( $draft_post_id ), 'Draft posts should be disabled.' );

		$pending_post_id = self::factory()->post->create(
			array(
				'post_status' => 'pending',
			)
		);
		$this->assertTrue( \Activitypub\is_post_disabled( $pending_post_id ), 'Pending posts should be disabled.' );

		$future_post_id = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
			)
		);
		$this->assertTrue( \Activitypub\is_post_disabled( $future_post_id ), 'Future posts should be disabled.' );
	}

	/**
	 * Test that draft and pending posts are not disabled during preview for authorized users.
	 *
	 * @covers \Activitypub\is_post_disabled
	 */
	public function test_is_post_disabled_preview_authorized() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\wp_set_current_user( $user_id );

		$draft_post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $user_id,
			)
		);

		$pending_post_id = self::factory()->post->create(
			array(
				'post_status' => 'pending',
				'post_author' => $user_id,
			)
		);

		// Without preview query var, both should be disabled.
		$this->assertTrue( \Activitypub\is_post_disabled( $draft_post_id ), 'Draft posts should be disabled without preview.' );
		$this->assertTrue( \Activitypub\is_post_disabled( $pending_post_id ), 'Pending posts should be disabled without preview.' );

		// With preview query var, both should not be disabled for authorized user.
		\set_query_var( 'preview', true );
		$this->assertFalse( \Activitypub\is_post_disabled( $draft_post_id ), 'Draft posts should not be disabled during preview for authorized user.' );
		$this->assertFalse( \Activitypub\is_post_disabled( $pending_post_id ), 'Pending posts should not be disabled during preview for authorized user.' );

		// Clean up.
		\set_query_var( 'preview', false );
	}

	/**
	 * Test that draft posts remain disabled during preview for unauthorized users.
	 *
	 * @covers \Activitypub\is_post_disabled
	 */
	public function test_is_post_disabled_draft_preview_unauthorized() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );

		$draft_post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $author_id,
			)
		);

		// Unauthenticated user with preview query var should still be disabled.
		\wp_set_current_user( 0 );
		\set_query_var( 'preview', true );
		$this->assertTrue( \Activitypub\is_post_disabled( $draft_post_id ), 'Draft posts should be disabled during preview for unauthenticated user.' );

		// Different user without edit capability should still be disabled.
		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\wp_set_current_user( $subscriber_id );
		$this->assertTrue( \Activitypub\is_post_disabled( $draft_post_id ), 'Draft posts should be disabled during preview for unauthorized user.' );

		// Clean up.
		\set_query_var( 'preview', false );
	}

	/**
	 * Test that private posts remain disabled even during preview.
	 *
	 * @covers \Activitypub\is_post_disabled
	 */
	public function test_is_post_disabled_private_preview() {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		\wp_set_current_user( $user_id );
		\set_query_var( 'preview', true );

		$private_post_id = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => $user_id,
			)
		);
		$this->assertTrue( \Activitypub\is_post_disabled( $private_post_id ), 'Private posts should be disabled even during preview.' );

		// Clean up.
		\set_query_var( 'preview', false );
	}

	/**
	 * Test that attachments on non-public parent posts are disabled.
	 *
	 * @covers \Activitypub\is_post_disabled
	 */
	public function test_is_post_disabled_attachment_parent_status() {
		\add_post_type_support( 'attachment', 'activitypub' );

		// Attachment on a published post should not be disabled.
		$published_post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$attachment_id     = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', $published_post_id );
		$this->assertFalse( \Activitypub\is_post_disabled( $attachment_id ), 'Attachment on published post should not be disabled.' );

		// Attachment on a draft post should be disabled.
		$draft_post_id       = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$draft_attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', $draft_post_id );
		$this->assertTrue( \Activitypub\is_post_disabled( $draft_attachment_id ), 'Attachment on draft post should be disabled.' );

		// Attachment on a private post should be disabled.
		$private_post_id       = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$private_attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', $private_post_id );
		$this->assertTrue( \Activitypub\is_post_disabled( $private_attachment_id ), 'Attachment on private post should be disabled.' );

		// Unattached attachment (no parent) should not be disabled.
		$unattached_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', 0 );
		$this->assertFalse( \Activitypub\is_post_disabled( $unattached_id ), 'Unattached attachment should not be disabled.' );

		// Clean up.
		\remove_post_type_support( 'attachment', 'activitypub' );
	}

	/**
	 * Test that previously federated posts with non-public statuses remain enabled.
	 *
	 * Federated posts that transition away from publish need to stay accessible
	 * so the scheduler can determine the correct activity type (Update or Delete).
	 *
	 * @covers \Activitypub\is_post_disabled
	 */
	public function test_is_post_disabled_federated_non_public_statuses() {
		// Draft post that was previously federated should NOT be disabled.
		$draft_post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
			)
		);
		\update_post_meta( $draft_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );
		$this->assertFalse( \Activitypub\is_post_disabled( $draft_post_id ), 'Federated draft posts should not be disabled.' );

		// Pending post that was previously federated should NOT be disabled.
		$pending_post_id = self::factory()->post->create(
			array(
				'post_status' => 'pending',
			)
		);
		\update_post_meta( $pending_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );
		$this->assertFalse( \Activitypub\is_post_disabled( $pending_post_id ), 'Federated pending posts should not be disabled.' );

		// Future post that was previously federated should NOT be disabled.
		$future_post_id = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
			)
		);
		\update_post_meta( $future_post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );
		$this->assertFalse( \Activitypub\is_post_disabled( $future_post_id ), 'Federated future posts should not be disabled.' );
	}

	/**
	 * Test is_post_disabled with private visibility.
	 *
	 * @covers \Activitypub\is_post_disabled
	 */
	public function test_is_post_disabled_private_visibility() {
		$visible_private_post_id = self::factory()->post->create();

		add_post_meta( $visible_private_post_id, 'activitypub_content_visibility', ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE );
		$this->assertTrue( \Activitypub\is_post_disabled( $visible_private_post_id ) );

		$visible_local_post_id = self::factory()->post->create();

		add_post_meta( $visible_local_post_id, 'activitypub_content_visibility', ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL );
		$this->assertTrue( \Activitypub\is_post_disabled( $visible_local_post_id ) );
	}

	/**
	 * Test is_post_disabled with invalid post.
	 *
	 * @covers \Activitypub\is_post_disabled
	 */
	public function test_is_post_disabled_invalid_post() {
		$this->assertTrue( \Activitypub\is_post_disabled( 0 ) );
		$this->assertTrue( \Activitypub\is_post_disabled( null ) );
		$this->assertTrue( \Activitypub\is_post_disabled( 999999 ) );
	}

	/**
	 * A publicly published post is queryable.
	 *
	 * @covers \Activitypub\is_post_publicly_queryable
	 */
	public function test_is_post_publicly_queryable_public_post() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->assertTrue( \Activitypub\is_post_publicly_queryable( $post_id ) );
	}

	/**
	 * A scheduled post is queryable during a preview request for a user who
	 * can edit it, so the Fediverse Preview works — and stays hidden otherwise.
	 *
	 * @covers \Activitypub\is_post_publicly_queryable
	 */
	public function test_is_post_publicly_queryable_scheduled_preview() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
				'post_author' => $user_id,
			)
		);

		// Without the preview query var, a scheduled post is not queryable.
		\wp_set_current_user( $user_id );
		$this->assertFalse( \Activitypub\is_post_publicly_queryable( $post_id ), 'Scheduled posts should not be queryable without preview.' );

		// With preview, the author gets the Fediverse Preview.
		\set_query_var( 'preview', true );
		$this->assertTrue( \Activitypub\is_post_publicly_queryable( $post_id ), 'Scheduled posts should be queryable during preview for authorized user.' );

		// Users without edit capability stay locked out even during preview.
		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\wp_set_current_user( $subscriber_id );
		$this->assertFalse( \Activitypub\is_post_publicly_queryable( $post_id ), 'Scheduled posts should not be queryable during preview for unauthorized user.' );

		// Clean up.
		\set_query_var( 'preview', false );
	}

	/**
	 * Non-public statuses, password-protected posts, and local/private visibility
	 * must not be queryable. Unlike is_post_disabled(), there is no lifecycle
	 * override — a previously federated post that is now non-public is still
	 * reported as not queryable.
	 *
	 * @covers \Activitypub\is_post_publicly_queryable
	 * @dataProvider data_non_public_post_overrides
	 *
	 * @param array $overrides Post overrides describing the non-public state.
	 */
	public function test_is_post_publicly_queryable_rejects_non_public( $overrides ) {
		$post_id = self::factory()->post->create(
			array_merge( array( 'post_status' => 'publish' ), $overrides )
		);

		$this->assertFalse( \Activitypub\is_post_publicly_queryable( $post_id ) );
	}

	/**
	 * Data provider for non-public post states.
	 *
	 * @return array[]
	 */
	public function data_non_public_post_overrides() {
		return array(
			'private'            => array( array( 'post_status' => 'private' ) ),
			'draft'              => array( array( 'post_status' => 'draft' ) ),
			'pending'            => array( array( 'post_status' => 'pending' ) ),
			'trash'              => array( array( 'post_status' => 'trash' ) ),
			'password protected' => array( array( 'post_password' => 'secret' ) ),
			'local visibility'   => array(
				array(
					'meta_input' => array( 'activitypub_content_visibility' => ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL ),
				),
			),
			'private visibility' => array(
				array(
					'meta_input' => array( 'activitypub_content_visibility' => ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE ),
				),
			),
		);
	}

	/**
	 * A previously-federated post that has since been moved to a non-public
	 * state is NOT queryable (is_post_disabled would return false here to let
	 * Delete fire; is_post_publicly_queryable has no such escape hatch).
	 *
	 * @covers \Activitypub\is_post_publicly_queryable
	 */
	public function test_is_post_publicly_queryable_rejects_previously_federated() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$post    = \get_post( $post_id );

		\Activitypub\set_wp_object_state( $post, ACTIVITYPUB_OBJECT_STATE_FEDERATED );

		\wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'private',
			)
		);

		$this->assertFalse( \Activitypub\is_post_publicly_queryable( $post_id ) );
		/* is_post_disabled flips back to false for this case so Delete can fire. */
		$this->assertFalse( \Activitypub\is_post_disabled( $post_id ) );
	}

	/**
	 * Invalid input never resolves via the global $post fallback.
	 *
	 * @covers \Activitypub\is_post_publicly_queryable
	 */
	public function test_is_post_publicly_queryable_invalid_input() {
		$this->assertFalse( \Activitypub\is_post_publicly_queryable( 0 ) );
		$this->assertFalse( \Activitypub\is_post_publicly_queryable( null ) );
		$this->assertFalse( \Activitypub\is_post_publicly_queryable( '' ) );
		$this->assertFalse( \Activitypub\is_post_publicly_queryable( 999999 ) );
	}

	/**
	 * `empty( $post )` input must not silently resolve to the loop's global
	 * $post during content-exposure checks.
	 *
	 * @covers \Activitypub\is_post_publicly_queryable
	 */
	public function test_is_post_publicly_queryable_ignores_global_post() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		global $post;
		$post = \get_post( $post_id );

		try {
			$this->assertFalse( \Activitypub\is_post_publicly_queryable( 0 ) );
			$this->assertFalse( \Activitypub\is_post_publicly_queryable( null ) );
		} finally {
			$post = null;
		}
	}

	/**
	 * An attachment inherits its parent's visibility. Parent checks include
	 * post_status, password, content visibility, and post-type support — not
	 * just the parent's post_status.
	 *
	 * @covers \Activitypub\is_post_publicly_queryable
	 */
	public function test_is_post_publicly_queryable_attachment_inherits_parent() {
		\add_post_type_support( 'attachment', 'activitypub' );

		$parent_public = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$attach_ok     = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => $parent_public,
			)
		);
		$this->assertTrue( \Activitypub\is_post_publicly_queryable( $attach_ok ), 'attachment of public parent is queryable' );

		$parent_private = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$attach_priv    = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => $parent_private,
			)
		);
		$this->assertFalse( \Activitypub\is_post_publicly_queryable( $attach_priv ), 'attachment of private parent is not queryable' );

		$parent_pw = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);
		$attach_pw = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => $parent_pw,
			)
		);
		$this->assertFalse( \Activitypub\is_post_publicly_queryable( $attach_pw ), 'attachment of password-protected parent is not queryable' );

		$parent_local = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'meta_input'  => array( 'activitypub_content_visibility' => ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL ),
			)
		);
		$attach_local = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => $parent_local,
			)
		);
		$this->assertFalse( \Activitypub\is_post_publicly_queryable( $attach_local ), 'attachment of local-visibility parent is not queryable' );

		$unattached = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_parent' => 0,
			)
		);
		$this->assertTrue( \Activitypub\is_post_publicly_queryable( $unattached ), 'unattached attachment is queryable' );
	}

	/**
	 * The activitypub_is_post_publicly_queryable filter can override the result.
	 *
	 * @covers \Activitypub\is_post_publicly_queryable
	 */
	public function test_is_post_publicly_queryable_filter() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		\add_filter( 'activitypub_is_post_publicly_queryable', '__return_false' );

		try {
			$this->assertFalse( \Activitypub\is_post_publicly_queryable( $post_id ) );
		} finally {
			\remove_filter( 'activitypub_is_post_publicly_queryable', '__return_false' );
		}
	}

	/**
	 * Test generate_post_summary function.
	 *
	 * @covers \Activitypub\generate_post_summary
	 * @dataProvider get_post_summary_data
	 *
	 * @param string $desc     The description of the test.
	 * @param array  $post     The post object.
	 * @param string $expected The expected summary.
	 * @param int    $length   The length of the summary.
	 */
	public function test_generate_post_summary( $desc, $post, $expected, $length = 500 ) {
		\add_shortcode(
			'activitypub_test_shortcode',
			function () {
				return 'mighty short code';
			}
		);

		$post_id = \wp_insert_post( $post );

		$this->assertEquals(
			$expected,
			\Activitypub\generate_post_summary( $post_id, $length ),
			$desc
		);

		\remove_shortcode( 'activitypub_test_shortcode' );
	}

	/**
	 * The summary is built from the filtered content, so it never shows what `the_content` hides.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_applies_content_filters() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => 'Teaser <!-- cut --> Hidden text',
				'post_excerpt' => '',
			)
		);

		$cut = static function ( $content ) use ( $post_id ) {
			if ( \get_the_ID() !== $post_id ) {
				return $content;
			}

			return \strstr( $content, '<!-- cut -->', true );
		};
		\add_filter( 'the_content', $cut, 8 );

		$summary = \Activitypub\generate_post_summary( $post_id );

		\remove_filter( 'the_content', $cut, 8 );

		$this->assertSame( 'Teaser', $summary );
	}

	/**
	 * A membership plugin can replace the excerpt using a block anywhere in the saved post.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_respects_excerpt_visibility_filter() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:paragraph --><p>Intro.</p><!-- /wp:paragraph -->'
					. '<!-- wp:more --><!--more--><!-- /wp:more -->'
					. '<!-- wp:example/premium /-->',
				'post_excerpt' => '',
			)
		);
		$hide    = static function ( $excerpt, $post ) {
			return \has_block( 'example/premium', $post ) ? 'Subscribers only.' : $excerpt;
		};
		\add_filter( 'get_the_excerpt', $hide, 20, 2 );
		$summary = \Activitypub\generate_post_summary( $post_id );
		\remove_filter( 'get_the_excerpt', $hide, 20 );

		$this->assertSame( 'Subscribers only.', $summary );
	}

	/**
	 * The summary stops at the more tag also on the post's own permalink, where core ignores the tag.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_stops_at_more_tag_on_permalink() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => 'Teaser <!--more--> ' . \str_repeat( 'rest ', 300 ),
				'post_excerpt' => '',
			)
		);

		$this->assertSame( 'Teaser', \Activitypub\generate_post_summary( $post_id ) );

		$this->go_to( \get_permalink( $post_id ) );

		$this->assertSame( 'Teaser', \Activitypub\generate_post_summary( $post_id ) );
	}

	/**
	 * Excerpt callbacks reading content from the loop see the same cutoff on the permalink.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_loop_content_respects_more() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => 'Intro<!--more-->After More',
				'post_excerpt' => '',
			)
		);
		$this->go_to( \get_permalink( $post_id ) );

		$from_loop = static function () {
			return \get_the_content();
		};
		\add_filter( 'get_the_excerpt', $from_loop, 20 );
		$summary = \Activitypub\generate_post_summary( $post_id );
		\remove_filter( 'get_the_excerpt', $from_loop, 20 );

		$this->assertSame( 'Intro', $summary );
	}

	/**
	 * The summary stops at the first More, off the permalink, on it and on its second page.
	 *
	 * @dataProvider more_block_data
	 * @covers \Activitypub\generate_post_summary
	 *
	 * @param string $content  Post markup.
	 * @param string $expected The summary.
	 */
	public function test_generate_post_summary_more_block( $content, $expected ) {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => $content,
				'post_excerpt' => '',
			)
		);

		$this->assertSame( $expected, \Activitypub\generate_post_summary( $post_id ) );
		$this->go_to( \get_permalink( $post_id ) );
		$this->assertSame( $expected, \Activitypub\generate_post_summary( $post_id ) );
		$this->go_to( \add_query_arg( 'page', 2, \get_permalink( $post_id ) ) );
		$this->assertSame( $expected, \Activitypub\generate_post_summary( $post_id ) );
	}

	/**
	 * More markers in saved block content.
	 *
	 * @return array[]
	 */
	public function more_block_data() {
		$first   = '<!-- wp:paragraph --><p>First</p><!-- /wp:paragraph -->';
		$rest    = '<!-- wp:paragraph --><p>Rest</p><!-- /wp:paragraph -->';
		$more    = '<!-- wp:more {"customText":"Read on"} --><!--more Read on--><!-- /wp:more -->';
		$columns = '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">'
			. $first . $more . $rest . '</div><!-- /wp:column --></div><!-- /wp:columns -->';

		return array(
			'top level'      => array( $first . $more . $rest, 'First' ),
			'columns'        => array( $columns, 'First Rest' ),
			'second marker'  => array( $columns . $more . $rest, 'First Rest Rest' ),
			'details'        => array(
				'<!-- wp:details --><details class="wp-block-details"><summary>Title</summary>' . $first . $more . $rest . '</details><!-- /wp:details -->',
				'Title First',
			),
			'inside HTML'    => array( $first . '<!-- wp:html --><p>Code</p><!--more--><p>More</p><!-- /wp:html -->' . $rest, 'First Code' ),
			'first in group' => array( '<!-- wp:group --><div class="wp-block-group">' . $more . $rest . '</div><!-- /wp:group -->', '' ),
			'paginated'      => array( 'Page one<!--nextpage-->Intro<!--more-->Rest', 'Page one' ),
		);
	}

	/**
	 * Building the summary puts the global post back the way it was.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_restores_global_post() {
		$queried = self::factory()->post->create();
		$current = self::factory()->post->create_and_get( array( 'post_excerpt' => '' ) );

		$this->go_to( \get_permalink( $queried ) );
		$GLOBALS['post'] = $current; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		\Activitypub\generate_post_summary( $current );

		$this->assertSame( $current->ID, $GLOBALS['post']->ID );
	}

	/**
	 * The summary keeps a mention as the full handle in plain text, for the object to link.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_keeps_full_handle() {
		$post_id = self::factory()->post->create(
			array(
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>Hello @username@example.org how are you</p><!-- /wp:paragraph -->',
			)
		);

		$this->assertSame( 'Hello @username@example.org how are you', \Activitypub\generate_post_summary( $post_id ) );
	}

	/**
	 * Building the summary puts the mention filter of excerpts back, and leaves it out if it was removed.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_restores_mention_filter() {
		$post_id  = self::factory()->post->create( array( 'post_excerpt' => '' ) );
		$callback = array( \Activitypub\Mention::class, 'the_excerpt' );

		\Activitypub\generate_post_summary( $post_id );
		$this->assertSame( 99, \has_filter( 'get_the_excerpt', $callback ) );

		\remove_filter( 'get_the_excerpt', $callback, 99 );
		\Activitypub\generate_post_summary( $post_id );
		$this->assertFalse( \has_filter( 'get_the_excerpt', $callback ) );

		\add_filter( 'get_the_excerpt', $callback, 99 );
	}

	/**
	 * Line breaks and lines that only hold whitespace collapse into a single space.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_collapses_whitespace_lines() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => 'First',
				'post_excerpt' => '',
			)
		);

		$spaces = static function ( $content ) {
			return $content . "\n   \n   \nSecond";
		};
		\add_filter( 'the_content', $spaces, 99 );

		$summary = \Activitypub\generate_post_summary( $post_id );

		\remove_filter( 'the_content', $spaces, 99 );

		$this->assertSame( 'First Second', $summary );
	}

	/**
	 * Content that plugins only add outside of excerpts, like a subscribe prompt, stays out of the summary.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_builds_an_excerpt() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => 'Hello',
				'post_excerpt' => '',
			)
		);

		$prompt = static function ( $content ) {
			return \doing_filter( 'get_the_excerpt' ) ? $content : $content . ' Subscribe to continue reading';
		};
		\add_filter( 'the_content', $prompt );

		$summary = \Activitypub\generate_post_summary( $post_id );

		\remove_filter( 'the_content', $prompt );

		$this->assertSame( 'Hello', $summary );
	}

	/**
	 * A theme's read-more link is replaced by the plugin's own.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_replaces_read_more() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => \str_repeat( 'word ', 200 ),
				'post_excerpt' => '',
			)
		);

		$read_more = static function () {
			return ' <a href="#">Continue reading</a>';
		};
		\add_filter( 'excerpt_more', $read_more );

		$summary = \Activitypub\generate_post_summary( $post_id );

		\remove_filter( 'excerpt_more', $read_more );

		$this->assertStringEndsWith( 'word […]', $summary );
	}

	/**
	 * The summary length is ours, not core's excerpt length.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_uses_its_own_length() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => \str_repeat( 'word ', 150 ),
				'post_excerpt' => '',
			)
		);

		$this->assertSame( \trim( \str_repeat( 'word ', 150 ) ), \Activitypub\generate_post_summary( $post_id, 1000 ) );
	}

	/**
	 * An excerpt that only holds whitespace counts as empty, so the length still applies.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_treats_blank_excerpt_as_empty() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => \str_repeat( 'word ', 200 ),
				'post_excerpt' => '  ',
			)
		);

		$this->assertStringEndsWith( 'word […]', \Activitypub\generate_post_summary( $post_id ) );
	}

	/**
	 * Blocks that are not text, like a search form, stay out of the summary.
	 *
	 * @covers \Activitypub\generate_post_summary
	 */
	public function test_generate_post_summary_skips_non_text_blocks() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph --><!-- wp:search {"label":"Search","buttonText":"Search"} /-->',
				'post_excerpt' => '',
			)
		);

		$this->assertSame( 'Hello', \Activitypub\generate_post_summary( $post_id ) );
	}

	/**
	 * Text inside a Cover or Details block is part of the summary.
	 *
	 * @dataProvider container_block_data
	 * @covers \Activitypub\generate_post_summary
	 *
	 * @param string $content  The post content.
	 * @param string $expected The expected summary.
	 */
	public function test_generate_post_summary_reads_container_blocks( $content, $expected ) {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => $content,
				'post_excerpt' => '',
			)
		);

		$this->assertSame( $expected, \Activitypub\generate_post_summary( $post_id ) );
		$this->assertNotContains( 'core/cover', \apply_filters( 'excerpt_allowed_wrapper_blocks', array() ), 'Excerpts on the website stay as they are.' );
		$this->assertNotContains( 'core/details', \apply_filters( 'excerpt_allowed_blocks', array() ), 'Excerpts on the website stay as they are.' );
	}

	/**
	 * Posts whose text is only inside a container block.
	 *
	 * @return array[]
	 */
	public function container_block_data() {
		return array(
			'cover'   => array( '<!-- wp:cover --><div class="wp-block-cover"><div class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph --></div></div><!-- /wp:cover -->', 'Hello' ),
			'details' => array( "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>Title</summary><!-- wp:paragraph -->\n<p>Hello</p>\n<!-- /wp:paragraph --></details>\n<!-- /wp:details -->", 'Title Hello' ),
		);
	}

	/**
	 * Data provider for test_generate_post_summary.
	 *
	 * @return array[]
	 */
	public function get_post_summary_data() {
		return array(
			array(
				'Excerpt',
				array(
					'post_excerpt' => 'Hello World',
				),
				'Hello World',
			),
			array(
				'Greek Excerpt',
				array(
					'post_excerpt' => 'Τι μπορεί να σου συμβεί σε μια βόλτα για να αγοράσεις μια βαλίτσα για τα ταξίδια σου; Όλα είναι πιθανά αν έχεις ανοιχτές τις "κεραίες" σου!',
				),
				'Τι μπορεί να σου συμβεί σε μια βόλτα για να αγοράσεις μια βαλίτσα για τα ταξίδια σου; Όλα είναι πιθανά αν έχεις ανοιχτές τις "κεραίες" σου!',
			),
			array(
				'Content',
				array(
					'post_content' => 'Hello World',
				),
				'Hello World',
			),
			array(
				'Content with more tag',
				array(
					'post_content' => 'Hello World <!--more--> More',
				),
				'Hello World',
			),
			array(
				'Excerpt with shortcode',
				array(
					'post_excerpt' => 'Hello World [activitypub_test_shortcode]',
				),
				'Hello World',
			),
			array(
				'Content with shortcode',
				array(
					'post_content' => 'Hello World [activitypub_test_shortcode]',
				),
				'Hello World',
			),
			array(
				'Excerpt more than limit',
				array(
					'post_excerpt' => 'Hello World Hello World Hello World Hello World Hello World',
				),
				'Hello World Hello World Hello World Hello World Hello World',
				10,
			),
			array(
				'Content more than limit',
				array(
					'post_content' => 'Hello World Hello World Hello World Hello World Hello World',
				),
				'Hello […]',
				10,
			),
			array(
				'Content without spaces more than limit',
				array(
					'post_content' => '吾輩は猫である。名前はまだ無い。どこで生れたかとんと見当がつかぬ。何でも薄暗いじめじめした所でニャーニャー泣いていた事だけは記憶している。',
				),
				'吾輩は猫である。名前はまだ無い。どこで […]',
				22,
			),
			array(
				'Content without spaces after a space more than limit',
				array(
					'post_content' => '猫 ' . \str_repeat( 'あ', 200 ),
				),
				'猫 ' . \str_repeat( 'あ', 95 ) . ' […]',
				100,
			),
			array(
				'Cyrillic content more than limit',
				array(
					'post_content' => 'Привет мир, как дела сегодня',
				),
				'Привет мир, как […]',
				20,
			),
			array(
				'Content with a long URL at the limit',
				array(
					'post_content' => 'Read https://example.com/' . \str_repeat( 'a', 100 ) . ' now',
				),
				'Read […]',
				100,
			),
			array(
				'Content that starts with a URL longer than the limit',
				array(
					'post_content' => 'https://example.com/' . \str_repeat( 'a', 100 ) . ' is long',
				),
				'https://example.com/' . \str_repeat( 'a', 100 ) . ' […]',
				100,
			),
			array(
				'Content with a word that ends at the limit',
				array(
					'post_content' => 'Hello World Hello World',
				),
				'Hello World […]',
				14,
			),
			array(
				'Content more than limit with more tag',
				array(
					'post_content' => 'Hello World Hello <!--more--> World Hello World Hello World Hello World',
				),
				'Hello […]',
				1,
			),
			array(
				'Test HTML content',
				array(
					'post_content' => '<p>Hello World</p>',
				),
				'Hello World',
			),
			array(
				'Test HTML content with anchor',
				array(
					'post_content' => 'Hello <a href="https://example.com">World</a>',
				),
				'Hello World',
			),
			array(
				'Test HTML excerpt',
				array(
					'post_excerpt' => '<p>Hello World</p>',
				),
				'Hello World',
			),
			array(
				'Test HTML excerpt with anchor',
				array(
					'post_excerpt' => 'Hello <a href="https://example.com">World</a>',
				),
				'Hello World',
			),
		);
	}

	/**
	 * Test is_ap_post function with ap_post post type.
	 *
	 * @covers \Activitypub\is_ap_post
	 */
	public function test_is_ap_post_with_ap_post_type() {
		$ap_post_id = wp_insert_post(
			array(
				'post_type'    => 'ap_post',
				'post_title'   => 'Test AP Post',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
			)
		);

		$this->assertTrue( \Activitypub\is_ap_post( $ap_post_id ), 'Should return true for ap_post post type' );
		$this->assertTrue( \Activitypub\is_ap_post( get_post( $ap_post_id ) ), 'Should return true when passed WP_Post object' );
	}

	/**
	 * Test is_ap_post function with regular post type.
	 *
	 * @covers \Activitypub\is_ap_post
	 */
	public function test_is_ap_post_with_regular_post() {
		$post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_title'   => 'Test Regular Post',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
			)
		);

		$this->assertFalse( \Activitypub\is_ap_post( $post_id ), 'Should return false for regular post' );
		$this->assertFalse( \Activitypub\is_ap_post( get_post( $post_id ) ), 'Should return false when passed WP_Post object' );
	}

	/**
	 * Test is_ap_post function with invalid post.
	 *
	 * @covers \Activitypub\is_ap_post
	 */
	public function test_is_ap_post_with_invalid_post() {
		$this->assertFalse( \Activitypub\is_ap_post( 999999 ), 'Should return false for non-existent post ID' );
		$this->assertFalse( \Activitypub\is_ap_post( null ), 'Should return false for null' );
		$this->assertFalse( \Activitypub\is_ap_post( false ), 'Should return false for false' );
	}

	/**
	 * Test is_ap_actor with a remote actor, a regular post and invalid input.
	 *
	 * @covers \Activitypub\is_ap_actor
	 */
	public function test_is_ap_actor() {
		$actor_id = self::factory()->post->create( array( 'post_type' => 'ap_actor' ) );
		$post_id  = self::factory()->post->create();

		$this->assertTrue( \Activitypub\is_ap_actor( $actor_id ), 'A remote actor by ID.' );
		$this->assertTrue( \Activitypub\is_ap_actor( \get_post( $actor_id ) ), 'A remote actor as WP_Post.' );
		$this->assertFalse( \Activitypub\is_ap_actor( $post_id ), 'A regular post.' );
		$this->assertFalse( \Activitypub\is_ap_actor( 999999 ), 'A post ID that does not exist.' );
		$this->assertFalse( \Activitypub\is_ap_actor( null ), 'No post.' );

		// An empty value does not fall back to the global post.
		$GLOBALS['post'] = \get_post( $actor_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertFalse( \Activitypub\is_ap_actor( null ), 'No post, with a remote actor as the global post.' );
		$this->assertFalse( \Activitypub\is_ap_actor( 0 ), 'Zero, with a remote actor as the global post.' );
		unset( $GLOBALS['post'] );
	}

	/**
	 * Test is_ap_post function with different post types.
	 *
	 * @covers \Activitypub\is_ap_post
	 */
	public function test_is_ap_post_with_various_post_types() {
		// Test with page.
		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Test Page',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
			)
		);
		$this->assertFalse( \Activitypub\is_ap_post( $page_id ), 'Should return false for page post type' );

		// Test with custom post type.
		register_post_type( 'custom_test_type' );
		$custom_id = wp_insert_post(
			array(
				'post_type'    => 'custom_test_type',
				'post_title'   => 'Test Custom',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
			)
		);
		$this->assertFalse( \Activitypub\is_ap_post( $custom_id ), 'Should return false for custom post type' );
	}

	/**
	 * A comment or actor URL does not resolve to the static front page.
	 *
	 * Core's url_to_postid() drops the query string, so `/?c=5` and `/?author=5` read as the home
	 * URL, which it maps to the front page.
	 *
	 * @covers \Activitypub\get_target_post_id
	 */
	public function test_get_target_post_id_ignores_front_page() {
		$front   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$post_id = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		\update_option( 'show_on_front', 'page' );
		\update_option( 'page_on_front', $front );

		$comment_url = \add_query_arg( 'c', $comment, \home_url( '/' ) );

		$this->assertSame( $post_id, get_target_post_id( $comment_url, $comment ), 'A comment URL leads to the comment\'s post.' );
		$this->assertSame( 0, get_target_post_id( \add_query_arg( 'author', 1, \home_url( '/' ) ) ), 'An actor URL is not a post.' );
		$this->assertSame( $post_id, get_target_post_id( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) ), 'A post id URL still resolves.' );
		$this->assertSame( $front, get_target_post_id( \add_query_arg( 'page_id', $front, \home_url( '/' ) ) ), 'The front page itself still resolves.' );
		$this->assertSame(
			$post_id,
			get_target_post_id(
				\add_query_arg(
					array(
						'p'    => $post_id,
						'lang' => 'de',
					),
					\home_url( '/' )
				)
			),
			'Other query arguments on a post URL are fine.'
		);

		$attachment = self::factory()->attachment->create( array( 'post_parent' => $post_id ) );
		$this->assertSame( $attachment, get_target_post_id( \add_query_arg( 'attachment_id', $attachment, \home_url( '/' ) ) ), 'An attachment URL still resolves.' );

		\delete_option( 'show_on_front' );
		\delete_option( 'page_on_front' );
	}
}
