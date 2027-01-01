<?php
/**
 * Test file for Admin.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Collection\Outbox;
use Activitypub\WP_Admin\Admin;

/**
 * Test class for Admin.
 *
 * @coversDefaultClass \Activitypub\WP_Admin\Admin
 */
class Test_Admin extends \WP_UnitTestCase {
	/**
	 * User ID for testing.
	 *
	 * @var int
	 */
	protected static $user_id;

	/**
	 * Set up test resources.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		self::$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		\get_user_by( 'id', self::$user_id )->add_cap( 'activitypub' );
	}

	/**
	 * Clean up test resources.
	 */
	public static function tear_down_after_class() {
		\wp_delete_user( self::$user_id );

		parent::tear_down_after_class();
	}

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();

		\wp_set_current_user( self::$user_id );
	}

	/**
	 * Create a post of the test user in a given federation state.
	 *
	 * @param string $state The ActivityPub object state.
	 * @param array  $args  Additional post arguments.
	 *
	 * @return int The post ID.
	 */
	private function create_post( $state = ACTIVITYPUB_OBJECT_STATE_FEDERATED, $args = array() ) {
		$post_id = self::factory()->post->create(
			\wp_parse_args(
				$args,
				array(
					'post_author' => self::$user_id,
					'post_status' => 'publish',
				)
			)
		);
		\update_post_meta( $post_id, 'activitypub_status', $state );

		return $post_id;
	}

	/**
	 * Run a handler that ends in a redirect and return the redirect target.
	 *
	 * @param callable $handler The handler to run.
	 *
	 * @return string The captured redirect URL.
	 */
	private function capture_redirect( $handler ) {
		$captured = '';
		$redirect = static function ( $location ) use ( &$captured ): void {
			$captured = $location;
			throw new \Exception( 'redirect' );
		};
		\add_filter( 'wp_redirect', $redirect );

		try {
			$handler();
			$this->fail( 'Expected a redirect.' );
		} catch ( \Exception $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		} finally {
			\remove_filter( 'wp_redirect', $redirect );
		}

		return $captured;
	}

	/**
	 * Test post_bulk_options adds the Remove from Fediverse option after the existing ones.
	 *
	 * @covers ::post_bulk_options
	 */
	public function test_post_bulk_options() {
		$result = Admin::post_bulk_options(
			array(
				'edit'  => 'Edit',
				'trash' => 'Move to Trash',
			)
		);

		$this->assertSame( array( 'edit', 'trash', 'activitypub_delete' ), \array_keys( $result ) );
		$this->assertEquals( 'Remove from Fediverse ⁂', $result['activitypub_delete'] );
	}

	/**
	 * Test handle_post_bulk_request returns early for non-activitypub actions.
	 *
	 * @covers ::handle_post_bulk_request
	 */
	public function test_handle_post_bulk_request_wrong_action() {
		$send_back = 'http://example.org/wp-admin/edit.php';

		$this->assertEquals( $send_back, Admin::handle_post_bulk_request( $send_back, 'trash', array( 1, 2, 3 ) ) );
	}

	/**
	 * The bulk action removes the federated posts from the Fediverse and counts the others.
	 *
	 * @covers ::handle_post_bulk_request
	 */
	public function test_handle_post_bulk_request_deletes_federated_posts() {
		$federated = $this->create_post();
		$pending   = $this->create_post( ACTIVITYPUB_OBJECT_STATE_PENDING );

		$result = Admin::handle_post_bulk_request( \admin_url( 'edit.php' ), 'activitypub_delete', array( $federated, $pending, 999999 ) );

		$this->assertStringContainsString( 'activitypub_deleted=1', $result );
		$this->assertStringContainsString( 'activitypub_not_deleted=2', $result );
		$this->assertSame( ACTIVITYPUB_OBJECT_STATE_DELETED, \get_post_meta( $federated, 'activitypub_status', true ) );
		$this->assertSame( ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL, \get_post_meta( $federated, 'activitypub_content_visibility', true ) );
		$this->assertSame( ACTIVITYPUB_OBJECT_STATE_PENDING, \get_post_meta( $pending, 'activitypub_status', true ) );
		$this->assertEmpty( \get_post_meta( $pending, 'activitypub_content_visibility', true ) );

		// The Delete goes to everyone and no longer carries the content.
		$outbox = \get_posts(
			array(
				'post_type'   => 'ap_outbox',
				'post_status' => 'any',
				'meta_key'    => '_activitypub_activity_type', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => 'Delete', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$this->assertCount( 1, $outbox );

		$activity = \json_decode( $outbox[0]->post_content, true );
		$this->assertSame( 'Tombstone', $activity['object']['type'] );
		$this->assertArrayNotHasKey( 'content', $activity['object'] );
		$this->assertContains( 'https://www.w3.org/ns/activitystreams#Public', $activity['to'] );
	}

	/**
	 * A post the current user cannot edit is not removed from the Fediverse.
	 *
	 * @covers ::handle_post_bulk_request
	 */
	public function test_handle_post_bulk_request_skips_posts_the_user_cannot_edit() {
		$post_id = $this->create_post();

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$result = Admin::handle_post_bulk_request( \admin_url( 'edit.php' ), 'activitypub_delete', array( $post_id ) );

		$this->assertStringContainsString( 'activitypub_deleted=0', $result );
		$this->assertStringContainsString( 'activitypub_not_deleted=1', $result );
		$this->assertSame( ACTIVITYPUB_OBJECT_STATE_FEDERATED, \get_post_meta( $post_id, 'activitypub_status', true ) );
	}

	/**
	 * A post whose Delete cannot be queued counts as not deleted and stays federated.
	 *
	 * @covers ::handle_post_bulk_request
	 */
	public function test_handle_post_bulk_request_counts_a_failed_delete() {
		$post_id = $this->create_post();

		// Fail every outbox insert.
		$fail_outbox = static function ( $maybe_empty, $postarr ) {
			return 'ap_outbox' === ( $postarr['post_type'] ?? '' ) ? true : $maybe_empty;
		};
		\add_filter( 'wp_insert_post_empty_content', $fail_outbox, 10, 2 );

		$result = Admin::handle_post_bulk_request( \admin_url( 'edit.php' ), 'activitypub_delete', array( $post_id ) );

		\remove_filter( 'wp_insert_post_empty_content', $fail_outbox, 10 );

		$this->assertStringContainsString( 'activitypub_deleted=0', $result );
		$this->assertStringContainsString( 'activitypub_not_deleted=1', $result );
		$this->assertEmpty( \get_post_meta( $post_id, 'activitypub_content_visibility', true ) );

		// A visibility the post had before is put back as well.
		\update_post_meta( $post_id, 'activitypub_content_visibility', ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC );
		\add_filter( 'wp_insert_post_empty_content', $fail_outbox, 10, 2 );
		Admin::handle_post_bulk_request( \admin_url( 'edit.php' ), 'activitypub_delete', array( $post_id ) );
		\remove_filter( 'wp_insert_post_empty_content', $fail_outbox, 10 );

		$this->assertSame( ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC, \get_post_meta( $post_id, 'activitypub_content_visibility', true ) );
	}

	/**
	 * Test row_actions adds a nonced, confirmed Remove from Fediverse link for federated posts.
	 *
	 * @covers ::row_actions
	 */
	public function test_row_actions_adds_soft_delete_for_federated_post() {
		$post_id = $this->create_post();

		$result = Admin::row_actions( array( 'edit' => '<a href="#">Edit</a>' ), \get_post( $post_id ) );

		$this->assertArrayHasKey( 'edit', $result );
		$this->assertArrayHasKey( 'activitypub_delete', $result );

		$link = $result['activitypub_delete'];
		$this->assertStringContainsString( 'Remove from Fediverse ⁂', $link );
		$this->assertStringContainsString( 'activitypub_delete_post', $link );
		$this->assertStringContainsString( 'post_id=' . $post_id, $link );
		$this->assertStringContainsString( '_wpnonce', $link );
		$this->assertStringContainsString( 'class="activitypub-delete-link"', $link );
		$this->assertStringContainsString( 'data-activitypub-confirm', $link );
		$this->assertStringNotContainsString( 'onclick', $link, 'Row action must not use an inline onclick handler.' );
		$this->assertStringContainsString( 'It stays on your site, but other servers may not show it again.', $link );
	}

	/**
	 * Test row_actions adds no Remove from Fediverse link for posts that are not federated.
	 *
	 * @covers ::row_actions
	 * @dataProvider data_not_federated_states
	 *
	 * @param string $state The ActivityPub object state.
	 */
	public function test_row_actions_no_soft_delete_when_not_federated( $state ) {
		$post_id = $this->create_post( $state );

		$result = Admin::row_actions( array( 'edit' => '<a href="#">Edit</a>' ), \get_post( $post_id ) );

		$this->assertArrayNotHasKey( 'activitypub_delete', $result );
	}

	/**
	 * Data provider for states that are not federated.
	 *
	 * @return array[] Test parameters.
	 */
	public function data_not_federated_states() {
		return array(
			'pending' => array( ACTIVITYPUB_OBJECT_STATE_PENDING ),
			'deleted' => array( ACTIVITYPUB_OBJECT_STATE_DELETED ),
			'failed'  => array( ACTIVITYPUB_OBJECT_STATE_FAILED ),
		);
	}

	/**
	 * Test row_actions returns unchanged for unsupported post types.
	 *
	 * @covers ::row_actions
	 */
	public function test_row_actions_unsupported_post_type() {
		\register_post_type( 'unsupported_type', array( 'public' => true ) );

		$post_id = $this->create_post( ACTIVITYPUB_OBJECT_STATE_FEDERATED, array( 'post_type' => 'unsupported_type' ) );

		$result = Admin::row_actions( array( 'edit' => '<a href="#">Edit</a>' ), \get_post( $post_id ) );

		\unregister_post_type( 'unsupported_type' );

		$this->assertArrayNotHasKey( 'activitypub_delete', $result );
	}

	/**
	 * Test row_actions returns unchanged for users without edit capability.
	 *
	 * @covers ::row_actions
	 */
	public function test_row_actions_no_capability() {
		$post_id = $this->create_post();

		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\wp_set_current_user( $subscriber_id );

		$result = Admin::row_actions( array( 'view' => '<a href="#">View</a>' ), \get_post( $post_id ) );

		$this->assertArrayNotHasKey( 'activitypub_delete', $result );
	}

	/**
	 * Test row_actions works with the page post type.
	 *
	 * @covers ::row_actions
	 */
	public function test_row_actions_with_page() {
		\add_post_type_support( 'page', 'activitypub' );

		$page_id = $this->create_post( ACTIVITYPUB_OBJECT_STATE_FEDERATED, array( 'post_type' => 'page' ) );

		$result = Admin::row_actions( array(), \get_post( $page_id ) );

		\remove_post_type_support( 'page', 'activitypub' );

		$this->assertArrayHasKey( 'activitypub_delete', $result );
	}

	/**
	 * A federated draft still gets the Remove from Fediverse action; the state decides, not the status.
	 *
	 * @covers ::row_actions
	 */
	public function test_row_actions_adds_soft_delete_for_federated_draft() {
		$post_id = $this->create_post( ACTIVITYPUB_OBJECT_STATE_FEDERATED, array( 'post_status' => 'draft' ) );

		$result = Admin::row_actions( array(), \get_post( $post_id ) );

		$this->assertArrayHasKey( 'activitypub_delete', $result );
	}

	/**
	 * Test add_removable_query_args keeps existing args and adds the Remove from Fediverse notice args.
	 *
	 * @covers ::add_removable_query_args
	 */
	public function test_add_removable_query_args() {
		$this->assertSame(
			array( 'existing_arg', 'activitypub_deleted', 'activitypub_not_deleted' ),
			Admin::add_removable_query_args( array( 'existing_arg' ) )
		);
	}

	/**
	 * Test register_post_bulk_actions registers filters for supported post types.
	 *
	 * @covers ::register_post_bulk_actions
	 */
	public function test_register_post_bulk_actions() {
		\remove_all_filters( 'bulk_actions-edit-post' );
		\remove_all_filters( 'handle_bulk_actions-edit-post' );

		Admin::register_post_bulk_actions();

		$this->assertNotFalse( \has_filter( 'bulk_actions-edit-post', array( Admin::class, 'post_bulk_options' ) ) );
		$this->assertNotFalse( \has_filter( 'handle_bulk_actions-edit-post', array( Admin::class, 'handle_post_bulk_request' ) ) );
	}

	/**
	 * The media library lists attachments on the upload screen, which has its own bulk-action hooks.
	 *
	 * @covers ::register_post_bulk_actions
	 */
	public function test_register_post_bulk_actions_uses_the_upload_screen_for_attachments() {
		\add_post_type_support( 'attachment', 'activitypub' );
		\remove_all_filters( 'bulk_actions-upload' );
		\remove_all_filters( 'bulk_actions-edit-attachment' );

		Admin::register_post_bulk_actions();

		\remove_post_type_support( 'attachment', 'activitypub' );

		$this->assertNotFalse( \has_filter( 'bulk_actions-upload', array( Admin::class, 'post_bulk_options' ) ) );
		$this->assertNotFalse( \has_filter( 'handle_bulk_actions-upload', array( Admin::class, 'handle_post_bulk_request' ) ) );
		$this->assertFalse( \has_filter( 'bulk_actions-edit-attachment', array( Admin::class, 'post_bulk_options' ) ) );
	}

	/**
	 * The confirm handlers for the Remove from Fediverse row and bulk actions are enqueued on the list screens.
	 *
	 * @covers ::enqueue_scripts
	 * @dataProvider data_list_screens
	 *
	 * @param string $hook_suffix The list screen.
	 */
	public function test_confirm_handler_enqueued_on_list_screens( $hook_suffix ) {
		\wp_scripts()->add_data( 'common', 'after', array() );
		\wp_enqueue_script( 'common' );
		Admin::enqueue_scripts( $hook_suffix );

		$after = \implode( '', (array) \wp_scripts()->get_data( 'common', 'after' ) );
		$this->assertStringContainsString( 'activitypub-delete-link', $after );
		$this->assertStringContainsString( 'activitypub_delete', $after );
		$this->assertStringContainsString( 'filter_action', $after, 'The Filter button runs no bulk action and asks nothing.' );
	}

	/**
	 * The list screens with Remove from Fediverse actions.
	 *
	 * @return array[] The hook suffix of each screen.
	 */
	public function data_list_screens() {
		return array(
			'posts' => array( 'edit.php' ),
			'media' => array( 'upload.php' ),
		);
	}

	/**
	 * Test that removing a single post sends a Delete and marks the post local-only.
	 *
	 * @covers ::handle_single_post_delete
	 */
	public function test_handle_single_post_delete_marks_post_local() {
		$post_id = $this->create_post();

		$_GET['post_id']  = $post_id;
		$_GET['_wpnonce'] = \wp_create_nonce( 'activitypub-delete-post-' . $post_id );

		$captured = $this->capture_redirect( array( Admin::class, 'handle_single_post_delete' ) );

		$this->assertStringContainsString( 'activitypub_deleted=1', $captured );
		$this->assertSame(
			ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL,
			\get_post_meta( $post_id, 'activitypub_content_visibility', true ),
			'A removed post must be marked local-only, not private.'
		);
		$this->assertSame(
			ACTIVITYPUB_OBJECT_STATE_DELETED,
			\get_post_meta( $post_id, 'activitypub_status', true ),
			'Sending the Delete activity must move the post to the deleted state.'
		);
	}

	/**
	 * Test that removing a single post with an invalid nonce is rejected.
	 *
	 * @covers ::handle_single_post_delete
	 */
	public function test_handle_single_post_delete_invalid_nonce() {
		$_GET['post_id']  = $this->create_post();
		$_GET['_wpnonce'] = 'invalid-nonce';

		$this->expectException( \WPDieException::class );
		Admin::handle_single_post_delete();
	}

	/**
	 * Removing a single post goes back to the list it came from.
	 *
	 * @covers ::handle_single_post_delete
	 */
	public function test_handle_single_post_delete_goes_back_to_the_list() {
		$post_id = $this->create_post();

		$_GET['post_id']              = $post_id;
		$_GET['_wpnonce']             = \wp_create_nonce( 'activitypub-delete-post-' . $post_id );
		$_REQUEST['_wp_http_referer'] = \admin_url( 'edit.php?paged=3&post_status=publish' );
		$captured                     = $this->capture_redirect( array( Admin::class, 'handle_single_post_delete' ) );
		unset( $_REQUEST['_wp_http_referer'] );

		$this->assertStringStartsWith( \admin_url( 'edit.php?paged=3&post_status=publish' ), $captured );
		$this->assertStringContainsString( 'activitypub_deleted=1', $captured );
	}

	/**
	 * An editor of a custom-capability post type can remove its posts from the Fediverse.
	 *
	 * @covers ::handle_post_bulk_request
	 */
	public function test_handle_post_bulk_request_allows_cpt_only_editor() {
		\register_post_type(
			'ap_event',
			array(
				'public'          => true,
				'capability_type' => array( 'ap_event', 'ap_events' ),
				'map_meta_cap'    => true,
				'supports'        => array( 'title', 'editor', 'activitypub' ),
			)
		);
		\add_role(
			'ap_event_editor',
			'AP Event Editor',
			array(
				'read'                     => true,
				'edit_ap_events'           => true,
				'edit_published_ap_events' => true,
				'publish_ap_events'        => true,
			)
		);
		$editor_id = self::factory()->user->create( array( 'role' => 'ap_event_editor' ) );
		\get_user_by( 'id', $editor_id )->add_cap( 'activitypub' );

		$post_id = $this->create_post(
			ACTIVITYPUB_OBJECT_STATE_FEDERATED,
			array(
				'post_type'   => 'ap_event',
				'post_author' => $editor_id,
			)
		);

		\wp_set_current_user( $editor_id );

		// Precondition: this user cannot edit regular posts but can edit its own CPT post.
		$this->assertFalse( \current_user_can( 'edit_posts' ) );
		$this->assertTrue( \current_user_can( 'edit_post', $post_id ) );

		Admin::handle_post_bulk_request( \admin_url( 'edit.php?post_type=ap_event' ), 'activitypub_delete', array( $post_id ) );

		\remove_role( 'ap_event_editor' );
		\unregister_post_type( 'ap_event' );

		$this->assertSame(
			ACTIVITYPUB_OBJECT_STATE_DELETED,
			\get_post_meta( $post_id, 'activitypub_status', true ),
			'A custom-capability editor must be able to remove its federated posts from the Fediverse.'
		);
	}

	/**
	 * The Source column is registered next to the other comment columns.
	 *
	 * @covers ::manage_comment_columns
	 */
	public function test_source_column_is_registered() {
		$columns = Admin::manage_comment_columns( array( 'author' => 'Author' ) );

		$this->assertArrayHasKey( 'comment_source', $columns );
	}

	/**
	 * A received comment links to the remote post it came from.
	 *
	 * @covers ::get_comment_source_link
	 * @covers ::manage_comments_custom_column
	 */
	public function test_received_comment_links_to_its_source() {
		$comment_id = self::factory()->comment->create();
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		\add_comment_meta( $comment_id, 'source_url', 'https://example.com/posts/123' );

		$link = Admin::get_comment_source_link( $comment_id );

		$this->assertStringStartsWith( '<a href="https://example.com/posts/123" title="https://example.com/posts/123" target="_blank" rel="noopener noreferrer">example.com', $link );
		$this->assertStringContainsString( 'dashicons-external', $link );
		$this->assertStringContainsString( 'screen-reader-text', $link );

		\ob_start();
		Admin::manage_comments_custom_column( 'comment_source', $comment_id );
		$this->assertStringContainsString( 'https://example.com/posts/123', \ob_get_clean() );
	}

	/**
	 * A source URL that is not a usable link is not linked.
	 *
	 * `esc_url()` returns an empty string for a URL with a disallowed protocol.
	 *
	 * @covers ::get_comment_source_link
	 */
	public function test_unusable_source_url_is_not_linked() {
		$comment_id = self::factory()->comment->create();
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		\add_comment_meta( $comment_id, 'source_url', 'javascript:alert(1)' );

		$this->assertSame( '', Admin::get_comment_source_link( $comment_id ) );
	}

	/**
	 * A received comment without a source URL gets no link.
	 *
	 * Reactions like Likes or Announces only store an ActivityPub ID as `source_id`,
	 * which is not always a browsable page.
	 *
	 * @covers ::get_comment_source_link
	 */
	public function test_comment_without_source_url_is_not_linked() {
		$comment_id = self::factory()->comment->create();
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );

		$this->assertSame( '', Admin::get_comment_source_link( $comment_id ) );

		\add_comment_meta( $comment_id, 'source_id', 'https://example.com/activity/1' );

		$this->assertSame( '', Admin::get_comment_source_link( $comment_id ) );
	}

	/**
	 * A local comment gets no link, even with a source URL in its meta.
	 *
	 * @covers ::get_comment_source_link
	 */
	public function test_local_comment_is_not_linked() {
		$comment_id = self::factory()->comment->create();
		\add_comment_meta( $comment_id, 'source_url', 'https://example.com/posts/123' );

		$this->assertSame( '', Admin::get_comment_source_link( $comment_id ) );
	}

	/**
	 * Saving the profile with a non-image header image id deletes the user option.
	 *
	 * @covers ::save_user_settings
	 */
	public function test_save_user_settings_rejects_non_image_header_image() {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\wp_set_current_user( $user_id );

		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'text/plain' ) );
		\update_user_option( $user_id, 'activitypub_header_image', 123 );

		$_REQUEST['_apnonce']              = \wp_create_nonce( 'activitypub-user-settings' );
		$_POST['activitypub_header_image'] = (string) $attachment_id;

		Admin::save_user_settings( $user_id );

		$this->assertFalse( \get_user_option( 'activitypub_header_image', $user_id ) );

		unset( $_REQUEST['_apnonce'], $_POST['activitypub_header_image'] );
	}

	/**
	 * Saving the profile with an image header image id stores the attachment id.
	 *
	 * @covers ::save_user_settings
	 */
	public function test_save_user_settings_stores_image_header_image() {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\wp_set_current_user( $user_id );

		$attachment_id = self::factory()->attachment->create_upload_object( AP_TESTS_DIR . '/data/assets/test.jpg' );

		$_REQUEST['_apnonce']              = \wp_create_nonce( 'activitypub-user-settings' );
		$_POST['activitypub_header_image'] = (string) $attachment_id;

		Admin::save_user_settings( $user_id );

		$this->assertSame( $attachment_id, (int) \get_user_option( 'activitypub_header_image', $user_id ) );

		unset( $_REQUEST['_apnonce'], $_POST['activitypub_header_image'] );
	}

	/**
	 * Every ActivityPub bulk action on the users screen requires the bulk-users nonce.
	 *
	 * Loops over all bulk actions the plugin registers, so a new one is covered as soon as it is added.
	 *
	 * @covers ::handle_bulk_request
	 */
	public function test_bulk_actions_require_nonce() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\wp_set_current_user( $admin_id );

		$actions   = \array_keys( Admin::user_bulk_options( array() ) );
		$actions[] = 'delete_actor_confirmed';

		foreach ( $actions as $action ) {
			$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			$died    = false;

			try {
				Admin::handle_bulk_request( 'users.php', $action, array( $user_id ) );
			} catch ( \WPDieException $e ) {
				$died = true;
			}

			$this->assertTrue( $died, \sprintf( 'Bulk action "%s" ran without a nonce.', $action ) );
			$this->assertFalse( \user_can( $user_id, 'activitypub' ), \sprintf( 'Bulk action "%s" changed the user without a nonce.', $action ) );
		}
	}

	/**
	 * An ActivityPub bulk action requires the capability to promote users.
	 *
	 * @covers ::handle_bulk_request
	 */
	public function test_bulk_action_requires_promote_users() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$user_id   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\wp_set_current_user( $editor_id );

		$_REQUEST['_wpnonce'] = \wp_create_nonce( 'bulk-users' );

		$died = false;
		try {
			Admin::handle_bulk_request( 'users.php', 'add_activitypub_cap', array( $user_id ) );
		} catch ( \WPDieException $e ) {
			$died = true;
		}

		unset( $_REQUEST['_wpnonce'] );

		$this->assertTrue( $died );
		$this->assertFalse( \user_can( $user_id, 'activitypub' ) );
	}

	/**
	 * An administrator with a valid nonce can enable users for ActivityPub.
	 *
	 * @covers ::handle_bulk_request
	 */
	public function test_bulk_action_with_nonce_adds_capability() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user_id  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\wp_set_current_user( $admin_id );

		$_REQUEST['_wpnonce'] = \wp_create_nonce( 'bulk-users' );

		$result = Admin::handle_bulk_request( 'users.php', 'add_activitypub_cap', array( $user_id ) );

		unset( $_REQUEST['_wpnonce'] );

		$this->assertSame( 'users.php', $result );
		$this->assertTrue( \user_can( $user_id, 'activitypub' ) );
	}

	/**
	 * On multisite, a bulk action only acts on members of the site.
	 *
	 * Adding a capability writes the capabilities of the current site, which makes the user a member.
	 *
	 * @covers ::handle_bulk_request
	 * @covers ::process_capability_removal
	 */
	public function test_bulk_action_only_acts_on_site_members() {
		if ( ! \is_multisite() ) {
			$this->markTestSkipped( 'Only multisite has users that are not members of the site.' );
		}

		$admin_id   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$member_id  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$outside_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\remove_user_from_blog( $outside_id, \get_current_blog_id() );
		\wp_set_current_user( $admin_id );

		$_REQUEST['_wpnonce'] = \wp_create_nonce( 'bulk-users' );

		Admin::handle_bulk_request( 'users.php', 'add_activitypub_cap', array( $member_id, $outside_id ) );

		unset( $_REQUEST['_wpnonce'] );

		$this->assertTrue( \user_can( $member_id, 'activitypub' ), 'A member is enabled.' );
		$this->assertFalse( \is_user_member_of_blog( $outside_id ), 'A user of the network does not become a member.' );
		$this->assertFalse( \user_can( $outside_id, 'activitypub' ) );

		// A removal sent with that user's ID does not delete an actor the site never had.
		Admin::process_capability_removal( array( $outside_id ), array( $outside_id ), 'users.php' );

		$deletes = \get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'any',
				'fields'      => 'ids',
				'author'      => $outside_id,
			)
		);
		$this->assertSame( array(), $deletes, 'No Delete is queued for a user who is not a member.' );
	}

	/**
	 * A bulk action sent from the users screen runs in the request that carries its nonce.
	 *
	 * Replays users.php: the list form sends `_wpnonce` and `_wp_http_referer`. For an action
	 * it does not know, core redirects without both when `$_GET['_wp_http_referer']` is set,
	 * otherwise it passes `wp_get_referer()` to the `handle_bulk_actions-users` filter.
	 *
	 * @covers ::keep_bulk_nonce
	 * @covers ::handle_bulk_request
	 */
	public function test_bulk_action_from_users_screen_keeps_its_nonce() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user_id  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\wp_set_current_user( $admin_id );

		$original_get           = $_GET; // phpcs:ignore WordPress.Security.NonceVerification -- Remembered only to be put back.
		$original_request       = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification -- Remembered only to be put back.
		$request_uri            = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Remembered only to be put back.
		$_SERVER['REQUEST_URI'] = '/wp-admin/users.php?action=add_activitypub_cap';

		$form = array(
			'action'           => 'add_activitypub_cap',
			'users'            => array( $user_id ),
			'_wpnonce'         => \wp_create_nonce( 'bulk-users' ),
			'_wp_http_referer' => '/wp-admin/users.php?role=subscriber',
		);

		try {
			$_GET     = $form;
			$_REQUEST = $form;

			Admin::keep_bulk_nonce();

			// With the field set, users.php would redirect without the nonce.
			$this->assertArrayNotHasKey( '_wp_http_referer', $_GET ); // phpcs:ignore WordPress.Security.NonceVerification

			$send_back = Admin::handle_bulk_request( \wp_get_referer(), 'add_activitypub_cap', array( $user_id ) );

			$this->assertSame( '/wp-admin/users.php?role=subscriber', $send_back );
			$this->assertTrue( \user_can( $user_id, 'activitypub' ) );

			// Bulk actions of other plugins keep the redirect of core.
			$_GET     = \array_merge( $form, array( 'action' => 'another_plugin_action' ) );
			$_REQUEST = $_GET; // phpcs:ignore WordPress.Security.NonceVerification

			Admin::keep_bulk_nonce();

			$this->assertArrayHasKey( '_wp_http_referer', $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		} finally {
			$_GET     = $original_get;
			$_REQUEST = $original_request;

			if ( null === $request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $request_uri;
			}
		}
	}

	/**
	 * Confirming the removal requires the same capability as the bulk action that leads to it.
	 *
	 * @covers ::handle_bulk_actor_delete_confirmation
	 */
	public function test_bulk_delete_confirmation_requires_promote_users() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\get_userdata( $user_id )->add_cap( 'edit_users' );
		\wp_set_current_user( $user_id );

		$_POST['_wpnonce'] = \wp_create_nonce( 'bulk-users' );

		$redirect = static function (): void {
			throw new \Exception( 'redirect' );
		};
		\add_filter( 'wp_redirect', $redirect );

		try {
			Admin::handle_bulk_actor_delete_confirmation();
			$result = 'returned';
		} catch ( \WPDieException $e ) {
			$result = 'died';
		} catch ( \Exception $e ) {
			$result = $e->getMessage();
		} finally {
			\remove_filter( 'wp_redirect', $redirect );
			unset( $_POST['_wpnonce'] );
		}

		$this->assertSame( 'died', $result );
	}

	/**
	 * Only the users of the removal that no longer publish to the Fediverse get a Delete.
	 *
	 * @covers ::process_capability_removal
	 */
	public function test_capability_removal_deletes_only_disabled_selected_users() {
		$disabled = self::factory()->user->create( array( 'role' => 'author' ) );
		$enabled  = self::factory()->user->create( array( 'role' => 'author' ) );
		$other    = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_userdata( $enabled )->add_cap( 'activitypub' );

		// As after the bulk action, which takes the capability away from the selected users.
		\get_userdata( $disabled )->remove_cap( 'activitypub' );
		\get_userdata( $other )->remove_cap( 'activitypub' );

		Admin::process_capability_removal( array( $disabled, $enabled ), array( $disabled, $enabled, $other ), 'users.php' );

		$deletes = \get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'any',
				'fields'      => 'ids',
				'author__in'  => array( $disabled, $enabled, $other ),
				'meta_key'    => '_activitypub_activity_type', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => 'Delete', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		$this->assertSame( array( $disabled ), \array_map( 'intval', \wp_list_pluck( \array_map( 'get_post', $deletes ), 'post_author' ) ) );
	}

	/**
	 * Bulk actions of other plugins pass through untouched, with or without a nonce.
	 *
	 * @covers ::handle_bulk_request
	 */
	public function test_other_bulk_actions_pass_through() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\wp_set_current_user( $user_id );

		$this->assertSame( 'users.php', Admin::handle_bulk_request( 'users.php', 'another_plugin_action', array( $user_id ) ) );
	}

	/**
	 * The one-time self-destruct notice is kept for users who cannot manage the site.
	 *
	 * @covers ::admin_notices
	 */
	public function test_self_destruct_notice_is_kept_for_users_without_manage_options() {
		\set_current_screen( 'dashboard' );
		\update_option( 'activitypub_self_destruct_complete', true );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		\ob_start();
		Admin::admin_notices();
		$output = \ob_get_clean();

		$this->assertStringNotContainsString( 'Self-Destruct Complete', $output );
		$this->assertNotEmpty( \get_option( 'activitypub_self_destruct_complete' ) );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		\ob_start();
		Admin::admin_notices();
		$output = \ob_get_clean();

		$this->assertStringContainsString( 'Self-Destruct Complete', $output );
		$this->assertFalse( \get_option( 'activitypub_self_destruct_complete' ) );

		\set_current_screen( 'front' );
	}
}
