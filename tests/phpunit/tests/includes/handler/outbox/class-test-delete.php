<?php
/**
 * Test file for Outbox Delete Handler.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Handler\Outbox;

use Activitypub\Handler\Outbox\Delete;
use Activitypub\Scheduler\Post;

/**
 * Test class for Outbox Delete Handler.
 *
 * @coversDefaultClass \Activitypub\Handler\Outbox\Delete
 */
class Test_Delete extends \WP_UnitTestCase {

	/**
	 * User ID.
	 *
	 * @var int
	 */
	public $user_id;

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		// Prevent wp_trash_post from triggering the full outbox chain.
		\remove_action( 'wp_after_insert_post', array( Post::class, 'triage' ), 33 );

		$this->user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		// The REST layer only dispatches to a handler for the authenticated owner.
		\wp_set_current_user( $this->user_id );
	}

	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		\add_action( 'wp_after_insert_post', array( Post::class, 'triage' ), 33, 4 );

		parent::tear_down();
	}

	/**
	 * Test outgoing Delete trashes the post.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_trashes_post() {
		$post_id   = self::factory()->post->create(
			array(
				'post_author' => $this->user_id,
				'post_status' => 'publish',
			)
		);
		$permalink = \get_permalink( $post_id );

		$data = array(
			'type'   => 'Delete',
			'object' => $permalink,
		);

		$result = Delete::handle_delete( $data, $this->user_id );

		$post = \get_post( $post_id );
		$this->assertEquals( 'trash', $post->post_status );
		$this->assertInstanceOf( \WP_Post::class, $result );
	}

	/**
	 * Test outgoing Delete fires action hook.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_fires_action() {
		$post_id   = self::factory()->post->create(
			array(
				'post_author' => $this->user_id,
				'post_status' => 'publish',
			)
		);
		$permalink = \get_permalink( $post_id );
		$fired     = false;

		$callback = function () use ( &$fired ): void {
			$fired = true;
		};
		\add_action( 'activitypub_outbox_handled_delete', $callback );

		$data = array(
			'type'   => 'Delete',
			'object' => $permalink,
		);

		Delete::handle_delete( $data, $this->user_id );

		$this->assertTrue( $fired, 'activitypub_outbox_handled_delete action should fire.' );

		\remove_action( 'activitypub_outbox_handled_delete', $callback );
	}

	/**
	 * Test outgoing Delete skips posts not owned by user.
	 *
	 * The caller is an editor, who may delete other users' posts in WordPress, so only the
	 * ownership check can refuse it.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_skips_unowned_post() {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		\wp_set_current_user( $editor );

		$other_user = self::factory()->user->create();
		$post_id    = self::factory()->post->create(
			array(
				'post_author' => $other_user,
				'post_status' => 'publish',
			)
		);
		$permalink  = \get_permalink( $post_id );

		$data = array(
			'type'   => 'Delete',
			'object' => $permalink,
		);

		$result = Delete::handle_delete( $data, $editor );

		$post = \get_post( $post_id );
		$this->assertEquals( 'publish', $post->post_status, 'Post should not be trashed by non-owner.' );
		$this->assertWPError( $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( 'https://w3id.org/fep/c180#actor-not-authorized', $result->get_error_data()['type'] );
	}

	/**
	 * Test outgoing Delete with empty object does nothing.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_empty_object() {
		$data = array(
			'type'   => 'Delete',
			'object' => '',
		);

		$result = Delete::handle_delete( $data, $this->user_id );
		$this->assertFalse( $result );
	}

	/**
	 * Test outgoing Delete with non-existent object is refused as an object that does not exist.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_nonexistent_object() {
		$data = array(
			'type'   => 'Delete',
			'object' => 'https://example.com/nonexistent-post',
		);

		$result = Delete::handle_delete( $data, $this->user_id );
		$this->assertWPError( $result );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 'https://w3id.org/fep/c180#object-does-not-exist', $result->get_error_data()['type'] );
	}

	/**
	 * Test outgoing Delete with object as array extracts ID.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_with_object_array() {
		$post_id   = self::factory()->post->create(
			array(
				'post_author' => $this->user_id,
				'post_status' => 'publish',
			)
		);
		$permalink = \get_permalink( $post_id );

		$data = array(
			'type'   => 'Delete',
			'object' => array(
				'type' => 'Tombstone',
				'id'   => $permalink,
			),
		);

		Delete::handle_delete( $data, $this->user_id );

		$post = \get_post( $post_id );
		$this->assertEquals( 'trash', $post->post_status );
	}

	/**
	 * Test outgoing Delete trashes a comment.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_trashes_comment() {
		$post_id    = self::factory()->post->create(
			array(
				'post_author' => $this->user_id,
			)
		);
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'user_id'         => $this->user_id,
			)
		);

		$comment_url = \add_query_arg( 'c', $comment_id, \trailingslashit( \home_url() ) );

		$data = array(
			'type'   => 'Delete',
			'object' => $comment_url,
		);

		$result = Delete::handle_delete( $data, $this->user_id );

		$comment = \get_comment( $comment_id );
		$this->assertEquals( 'trash', $comment->comment_approved );
		$this->assertInstanceOf( \WP_Comment::class, $result );
	}

	/**
	 * Test outgoing Delete of a post that is already in the trash is refused as an object that does not exist.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_trashed_post() {
		$post_id = self::factory()->post->create( array( 'post_author' => $this->user_id ) );
		\wp_trash_post( $post_id );

		$data = array(
			'type'   => 'Delete',
			'object' => \add_query_arg( 'p', $post_id, \trailingslashit( \home_url() ) ),
		);

		$result = Delete::handle_delete( $data, $this->user_id );

		$this->assertWPError( $result );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 'https://w3id.org/fep/c180#object-does-not-exist', $result->get_error_data()['type'] );
	}

	/**
	 * Test outgoing Delete of a comment that is already in the trash is refused as an object that does not exist.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_trashed_comment() {
		$post_id    = self::factory()->post->create( array( 'post_author' => $this->user_id ) );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'user_id'         => $this->user_id,
			)
		);
		\wp_trash_comment( $comment_id );
		$trash_calls = \did_action( 'trash_comment' );

		$data = array(
			'type'   => 'Delete',
			'object' => \add_query_arg( 'c', $comment_id, \trailingslashit( \home_url() ) ),
		);

		$result = Delete::handle_delete( $data, $this->user_id );

		$this->assertWPError( $result );
		$this->assertSame( 'https://w3id.org/fep/c180#object-does-not-exist', $result->get_error_data()['type'] );
		$this->assertSame( $trash_calls, \did_action( 'trash_comment' ), 'A comment already in the trash is not trashed again.' );
	}

	/**
	 * Test outgoing Delete that WordPress could not trash answers with a server error.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_trash_failure() {
		$post_id = self::factory()->post->create( array( 'post_author' => $this->user_id ) );

		$data = array(
			'type'   => 'Delete',
			'object' => \get_permalink( $post_id ),
		);

		\add_filter( 'pre_trash_post', '__return_false' );
		$result = Delete::handle_delete( $data, $this->user_id );
		\remove_filter( 'pre_trash_post', '__return_false' );

		$this->assertWPError( $result );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertArrayNotHasKey( 'type', $result->get_error_data() );
	}

	/**
	 * Test outgoing Delete skips comments not owned by user.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_skips_unowned_comment() {
		$other_user = self::factory()->user->create();
		$post_id    = self::factory()->post->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'user_id'         => $other_user,
			)
		);

		$comment_url = \add_query_arg( 'c', $comment_id, \trailingslashit( \home_url() ) );

		$data = array(
			'type'   => 'Delete',
			'object' => $comment_url,
		);

		$result = Delete::handle_delete( $data, $this->user_id );

		$comment = \get_comment( $comment_id );
		$this->assertEquals( '1', $comment->comment_approved, 'Comment should not be trashed by non-owner.' );
		$this->assertWPError( $result );
		$this->assertSame( 'https://w3id.org/fep/c180#actor-not-authorized', $result->get_error_data()['type'] );
	}

	/**
	 * Test that init registers the filter.
	 *
	 * @covers ::init
	 */
	public function test_init_registers_filter() {
		Delete::init();

		$this->assertNotFalse(
			\has_filter( 'activitypub_outbox_delete', array( Delete::class, 'handle_delete' ) ),
			'Filter should be registered.'
		);
	}

	/**
	 * A user who owns the post but may not delete it is refused.
	 *
	 * A contributor cannot delete their own post once it is published, so ownership alone
	 * must not be enough.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_requires_the_capability_on_an_own_post() {
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		\wp_set_current_user( $contributor );

		$post_id = self::factory()->post->create(
			array(
				'post_author' => $contributor,
				'post_status' => 'publish',
			)
		);

		$data = array(
			'type'   => 'Delete',
			'object' => \get_permalink( $post_id ),
		);

		Delete::handle_delete( $data, $contributor );

		$this->assertEquals( 'publish', \get_post( $post_id )->post_status );
	}

	/**
	 * Test that the blog actor can only delete posts its user may delete.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_as_blog_actor_requires_capability() {
		$other_user = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id    = self::factory()->post->create(
			array(
				'post_author' => $other_user,
				'post_status' => 'publish',
			)
		);
		$data       = array(
			'type'   => 'Delete',
			'object' => \get_permalink( $post_id ),
		);

		// An author acting as the blog still can't delete someone else's post.
		Delete::handle_delete( $data, 0 );

		$this->assertEquals( 'publish', \get_post_status( $post_id ) );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Delete::handle_delete( $data, 0 );

		$this->assertEquals( 'trash', \get_post_status( $post_id ) );
	}

	/**
	 * Test that a user can delete their own comment on someone else's post.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_trashes_own_comment_on_other_post() {
		$other_user = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id    = self::factory()->post->create( array( 'post_author' => $other_user ) );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'user_id'         => $this->user_id,
			)
		);

		$result = Delete::handle_delete(
			array(
				'type'   => 'Delete',
				'object' => \add_query_arg( 'c', $comment_id, \trailingslashit( \home_url() ) ),
			),
			$this->user_id
		);

		$this->assertInstanceOf( \WP_Comment::class, $result );
		$this->assertEquals( 'trash', \get_comment( $comment_id )->comment_approved );
	}

	/**
	 * Test that the blog actor can only delete comments its user may edit.
	 *
	 * @covers ::handle_delete
	 */
	public function test_handle_delete_comment_as_blog_actor_requires_capability() {
		$other_user = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id    = self::factory()->post->create( array( 'post_author' => $other_user ) );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'user_id'         => $other_user,
			)
		);
		$data       = array(
			'type'   => 'Delete',
			'object' => \add_query_arg( 'c', $comment_id, \trailingslashit( \home_url() ) ),
		);

		// An author acting as the blog can't delete a comment on someone else's post.
		Delete::handle_delete( $data, 0 );
		$this->assertEquals( '1', \get_comment( $comment_id )->comment_approved );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Delete::handle_delete( $data, 0 );
		$this->assertEquals( 'trash', \get_comment( $comment_id )->comment_approved );
	}
}
