<?php
/**
 * Test Mastodon import class.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\WP_Admin\Import;

use Activitypub\WP_Admin\Import\Mastodon;
use ReflectionClass;

/**
 * Test Mastodon import class.
 */
class Test_Mastodon extends \WP_UnitTestCase {

	/**
	 * Test user ID.
	 *
	 * @var int
	 */
	protected $user_id;

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		// Create a test user for imports.
		$this->user_id = self::factory()->user->create(
			array(
				'role' => 'administrator',
			)
		);
	}

	/**
	 * Test that import_posts() handles stdClass objects correctly.
	 *
	 * This reproduces the bug reported in:
	 * https://wordpress.org/support/topic/import-mastodon-beta/page/2/#post-18701387
	 *
	 * The bug occurs because:
	 * 1. Mastodon::import() uses json_decode() without the associative flag (line 236)
	 * 2. This creates stdClass objects instead of arrays
	 * 3. get_object_vars() is used on line 287 to convert top-level to array
	 * 4. But nested 'object' property remains a stdClass
	 * 5. extract_recipients_from_activity_property() fails with "Cannot use object of type stdClass as array"
	 */
	public function test_import_posts_with_stdclass_objects() {
		// Create a realistic Mastodon outbox.json structure.
		$outbox_json = wp_json_encode(
			array(
				'@context'     => 'https://www.w3.org/ns/activitystreams',
				'id'           => 'https://mastodon.social/users/example/outbox',
				'type'         => 'OrderedCollection',
				'orderedItems' => array(
					// Public Create activity with nested recipients.
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'cc'        => array( 'https://mastodon.social/users/example/followers' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Hello world from Mastodon!</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'cc'        => array( 'https://mastodon.social/users/example/followers' ),
							'tag'       => array(),
						),
					),
					// Activity with only nested recipients (no top-level to/cc).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T11:00:00Z',
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/2',
							'type'      => 'Note',
							'content'   => '<p>Another public post</p>',
							'published' => '2024-01-15T11:00:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		/*
		 * Simulate what Mastodon import does: json_decode WITH associative flag.
		 * This ensures all data is arrays, not stdClass objects.
		 */
		$outbox = json_decode( $outbox_json, true );

		// Use reflection to set the private static properties.
		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		/*
		 * Call the import_posts method.
		 * This should NOT throw a fatal error "Cannot use object of type stdClass as array".
		 */
		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		// If we get here without a fatal error, the bug is fixed!
		$this->assertTrue( $result, 'import_posts should return true on success' );
		$this->assertStringContainsString( 'Imported 2 posts', $output, 'Should output import count' );

		// Verify posts were created.
		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 2, $posts, 'Should import 2 public posts' );
	}

	/**
	 * Test that private posts are skipped during import.
	 */
	public function test_import_posts_skips_private_posts() {
		// Create outbox with both public and private posts.
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					// Public post.
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Public post</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
					// Private post (no public recipient).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T11:00:00Z',
						'to'        => array( 'https://mastodon.social/users/alice' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/2',
							'type'      => 'Note',
							'content'   => '<p>Private message</p>',
							'published' => '2024-01-15T11:00:00Z',
							'to'        => array( 'https://mastodon.social/users/alice' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Imported 1 post', $output, 'Should output import count' );

		// Should only import the public post, not the private one.
		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'Should only import 1 public post, skipping the private one' );
	}

	/**
	 * Test that Announce activities (boosts) are skipped.
	 */
	public function test_import_posts_skips_announce_activities() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					// Public Create activity.
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Original post</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
					// Announce activity (boost/reblog).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Announce',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T11:00:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => 'https://mastodon.social/users/other/statuses/123',
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Imported 1 post', $output, 'Should output import count' );

		// Should only import the Create activity, not the Announce.
		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'Should only import 1 Create activity, skipping Announce' );
	}

	/**
	 * Test importing posts with hashtags.
	 */
	public function test_import_posts_with_hashtags() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Post with #hashtag and #another</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(
								array(
									'type' => 'Hashtag',
									'name' => '#hashtag',
									'href' => 'https://mastodon.social/tags/hashtag',
								),
								array(
									'type' => 'Hashtag',
									'name' => '#another',
									'href' => 'https://mastodon.social/tags/another',
								),
							),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Imported', $output, 'Should output import message' );

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'Should import 1 post with hashtags' );

		// Check that tags were added.
		$tags = wp_get_post_tags( $posts[0]->ID, array( 'fields' => 'names' ) );
		$this->assertContains( 'hashtag', $tags, 'Should have hashtag tag' );
		$this->assertContains( 'another', $tags, 'Should have another tag' );
	}

	/**
	 * Test importing posts with summary (content warning).
	 */
	public function test_import_posts_with_summary() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'summary'   => 'Content Warning',
							'content'   => '<p>Sensitive content here</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Imported', $output, 'Should output import message' );

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'Should import 1 post with summary' );
		$this->assertSame( 'Content Warning', $posts[0]->post_excerpt, 'Should use summary as excerpt' );
		// Content should be converted to blocks by the filter hook.
		$this->assertStringContainsString( '<p>Sensitive content here</p>', $posts[0]->post_content, 'Should have content' );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $posts[0]->post_content, 'Should be converted to blocks' );
	}

	/**
	 * Test importing posts without tags array.
	 */
	public function test_import_posts_without_tags() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Post without tags</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							// No 'tag' field at all.
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		// Should not throw an error about missing 'tag' key.
		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Imported', $output, 'Should output import message' );

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'Should import 1 post without tags' );
	}

	/**
	 * Test that post metadata is set correctly.
	 */
	public function test_import_posts_sets_metadata() {
		$source_id = 'https://mastodon.social/users/example/statuses/123456';

		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/123456/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => $source_id,
							'type'      => 'Note',
							'content'   => '<p>Test post</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Imported', $output, 'Should output import message' );

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts );

		// Check metadata.
		$post_source_id = get_post_meta( $posts[0]->ID, '_source_id', true );
		$this->assertSame( $source_id, $post_source_id, 'Should set _source_id meta' );

		// Check post format.
		$post_format = get_post_format( $posts[0]->ID );
		$this->assertSame( 'status', $post_format, 'Should set post format to status' );
	}

	/**
	 * Test that duplicate posts are skipped.
	 */
	public function test_import_posts_skips_duplicates() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Unique content for duplicate test</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		// First import.
		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();
		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Imported 1 post', $output, 'Should output import count' );

		$posts_after_first = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts_after_first );

		// Second import with same data.
		$outbox_property->setValue( null, $outbox );
		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();
		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Skipped posts', $output, 'Should output skipped message' );
		$this->assertStringContainsString( 'Imported 0 posts', $output, 'Should output zero imports' );

		$posts_after_second = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		// Should still be 1 post, not 2.
		$this->assertCount( 1, $posts_after_second, 'Should skip duplicate posts' );
	}

	/**
	 * Test posts with different recipient field combinations.
	 */
	public function test_import_posts_with_different_recipient_fields() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					// Post with 'to' field.
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Public via to</p>',
							'published' => '2024-01-15T10:30:00Z',
							'tag'       => array(),
						),
					),
					// Post with 'cc' field.
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:31:00Z',
						'cc'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/2',
							'type'      => 'Note',
							'content'   => '<p>Public via cc</p>',
							'published' => '2024-01-15T10:31:00Z',
							'tag'       => array(),
						),
					),
					// Post with nested object 'to'.
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/3/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:32:00Z',
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/3',
							'type'      => 'Note',
							'content'   => '<p>Public via object.to</p>',
							'published' => '2024-01-15T10:32:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Imported 3 posts', $output, 'Should output import count' );

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		// All 3 should be imported as they're all public.
		$this->assertCount( 3, $posts, 'Should import all 3 public posts with different recipient fields' );
	}

	/**
	 * Test that self-replies are imported as comments, with the dates in the site time zone.
	 */
	public function test_import_self_replies_as_comments() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					// Root post.
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Root post</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
					// Self-reply (thread continuation).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:35:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/2',
							'type'      => 'Note',
							'content'   => '<p>Thread continuation</p>',
							'published' => '2024-01-15T10:35:00Z',
							'inReplyTo' => 'https://mastodon.social/users/example/statuses/1',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		// The archive dates are in UTC, the site shows its local time.
		update_option( 'timezone_string', 'Europe/Berlin' );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );

		// Should have 1 post.
		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'Should import 1 root post' );
		$this->assertStringContainsString( 'Root post', $posts[0]->post_content );
		$this->assertSame( '2024-01-15 10:30:00', $posts[0]->post_date_gmt );
		$this->assertSame( '2024-01-15 11:30:00', $posts[0]->post_date );

		// Should have 1 comment on that post.
		$comments = get_comments( array( 'post_id' => $posts[0]->ID ) );
		$this->assertCount( 1, $comments, 'Should import 1 self-reply as comment' );
		$this->assertStringContainsString( 'Thread continuation', $comments[0]->comment_content );
		$this->assertSame( '2024-01-15 10:35:00', $comments[0]->comment_date_gmt );
		$this->assertSame( '2024-01-15 11:35:00', $comments[0]->comment_date );

		// Check comment metadata.
		$source_id = get_comment_meta( $comments[0]->comment_ID, 'source_id', true );
		$this->assertSame( 'https://mastodon.social/users/example/statuses/2', $source_id );

		// Verify output messages.
		$this->assertStringContainsString( 'Imported 1 post', $output );
		$this->assertStringContainsString( 'Imported 1 comment', $output );
	}

	/**
	 * Test that posts and self-replies with a `published` that is not a string are imported with the current date.
	 */
	public function test_import_posts_with_published_of_wrong_type() {
		$outbox = array(
			'orderedItems' => array(
				array(
					'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
					'type'      => 'Create',
					'actor'     => 'https://mastodon.social/users/example',
					'published' => array( '2024-01-15T10:30:00Z' ),
					'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					'object'    => array(
						'id'      => 'https://mastodon.social/users/example/statuses/1',
						'type'    => 'Note',
						'content' => '<p>Root post</p>',
						'to'      => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'tag'     => array(),
					),
				),
				array(
					'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
					'type'      => 'Create',
					'actor'     => 'https://mastodon.social/users/example',
					'published' => array( '2024-01-15T10:35:00Z' ),
					'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					'object'    => array(
						'id'        => 'https://mastodon.social/users/example/statuses/2',
						'type'      => 'Note',
						'content'   => '<p>Thread continuation</p>',
						'inReplyTo' => 'https://mastodon.social/users/example/statuses/1',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'tag'       => array(),
					),
				),
			),
		);

		$reflection = new ReflectionClass( Mastodon::class );
		foreach ( array(
			'outbox'            => $outbox,
			'author'            => $this->user_id,
			'fetch_attachments' => false,
		) as $name => $value ) {
			$property = $reflection->getProperty( $name );
			if ( \PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, $value );
		}

		ob_start();
		$result = Mastodon::import_posts();
		ob_end_clean();

		$this->assertTrue( $result );

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);
		$this->assertCount( 1, $posts );
		$this->assertGreaterThan( \time() - HOUR_IN_SECONDS, \strtotime( $posts[0]->post_date_gmt ) );

		$comments = get_comments( array( 'post_id' => $posts[0]->ID ) );
		$this->assertCount( 1, $comments );
		$this->assertGreaterThan( \time() - HOUR_IN_SECONDS, \strtotime( $comments[0]->comment_date_gmt ) );
	}

	/**
	 * Test that items, dates, replies, tags and attachments of unexpected types are skipped, not fatal.
	 */
	public function test_import_posts_with_values_of_wrong_type() {
		$public = array( 'https://www.w3.org/ns/activitystreams#Public' );
		$outbox = array(
			'orderedItems' => array(
				'https://mastodon.social/users/example/statuses/0/activity',
				array(
					'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
					'type'      => 'Create',
					'actor'     => 'https://mastodon.social/users/example',
					'published' => 'not a date',
					'to'        => $public,
					'object'    => array(
						'id'         => 'https://mastodon.social/users/example/statuses/1',
						'type'       => 'Note',
						'content'    => '<p>Reply of wrong type</p>',
						'inReplyTo'  => array( 'https://mastodon.social/users/example/statuses/0' ),
						'to'         => $public,
						'tag'        => array(
							'#text',
							array(
								'type' => 'Hashtag',
								'name' => array( '#list' ),
							),
							array(
								'type' => 'Hashtag',
								'name' => '#kept',
							),
						),
						'attachment' => array(
							'https://mastodon.social/media/1.jpg',
							array(
								'url'       => array( '/media/2.jpg' ),
								'mediaType' => array( 'image/jpeg' ),
							),
						),
					),
				),
				array(
					'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
					'type'      => 'Create',
					'actor'     => array( 'https://mastodon.social/users/example' ),
					'published' => '2024-01-15T10:35:00Z',
					'to'        => $public,
					'object'    => array(
						'id'         => 'https://mastodon.social/users/example/statuses/2',
						'type'       => 'Note',
						'content'    => '<p>Actor of wrong type</p>',
						'inReplyTo'  => 'https://mastodon.social/users/example/statuses/1',
						'to'         => $public,
						'attachment' => 'https://mastodon.social/media/3.jpg',
					),
				),
				array(
					'id'        => 'https://mastodon.social/users/example/statuses/3/activity',
					'type'      => 'Create',
					'actor'     => 'https://mastodon.social/users/example',
					'published' => '0000-00-00T00:00:00Z',
					'to'        => $public,
					'object'    => array(
						'id'      => 'https://mastodon.social/users/example/statuses/3',
						'type'    => 'Note',
						'content' => '<p>Date before year 0</p>',
						'to'      => $public,
					),
				),
			),
		);

		$reflection = new ReflectionClass( Mastodon::class );
		$set        = static function ( $name, $value ) use ( $reflection ): void {
			$property = $reflection->getProperty( $name );
			if ( \PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, $value );
		};
		$set( 'outbox', $outbox );
		$set( 'author', $this->user_id );
		$set( 'fetch_attachments', true );

		ob_start();
		$result = Mastodon::import_posts();
		ob_end_clean();

		$this->assertTrue( $result );

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
		$this->assertCount( 3, $posts );
		$this->assertGreaterThan( \time() - HOUR_IN_SECONDS, \strtotime( $posts[0]->post_date ) );
		$this->assertSame( '2024-01-15 10:35:00', $posts[1]->post_date );
		$this->assertGreaterThan( \time() - HOUR_IN_SECONDS, \strtotime( $posts[2]->post_date ) );
		$this->assertSame( array( 'kept' ), wp_get_post_tags( $posts[0]->ID, array( 'fields' => 'names' ) ) );
		$this->assertEmpty( get_attached_media( '', $posts[0]->ID ) );

		// An outbox whose items are not a list imports nothing.
		$set( 'outbox', array( 'orderedItems' => 'https://mastodon.social/users/example/outbox' ) );
		$set( 'fetch_attachments', false );

		ob_start();
		$result = Mastodon::import_posts();
		ob_end_clean();

		$this->assertTrue( $result );
	}

	/**
	 * Test that script markup in an archived self-reply is stripped before storage.
	 *
	 * Covers scripts and inline styles. Self-replies are committed with
	 * wp_insert_comment(), which does not run the `pre_comment_*` filter chain, so nothing
	 * else on this path would filter the content. Core prints `comment_content` unescaped
	 * on the front end and in the Dashboard "Activity" widget, so a `position:fixed`
	 * comment would cover the page.
	 */
	public function test_import_self_replies_sanitizes_comment_content() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Root post</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:35:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/2',
							'type'      => 'Note',
							'content'   => '<div style="position:fixed;top:0;left:0;width:100%;height:100%;z-index:99999;background-image:url(https://remote.example/track)">Reply<script>alert(1)</script><iframe srcdoc="x"></iframe><img src=x onerror="alert(1)"></div>',
							'published' => '2024-01-15T10:35:00Z',
							'inReplyTo' => 'https://mastodon.social/users/example/statuses/1',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$this->set_up_import( json_decode( $outbox_json, true ) );

		ob_start();
		Mastodon::import_posts();
		ob_get_clean();

		$posts    = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);
		$comments = get_comments( array( 'post_id' => $posts[0]->ID ) );

		$this->assertCount( 1, $comments, 'Should import 1 self-reply as comment' );

		$content = $comments[0]->comment_content;

		$this->assertStringNotContainsString( '<script', $content, 'Script tags must not be stored.' );
		$this->assertStringNotContainsString( '<iframe', $content, 'Iframes must not be stored.' );
		$this->assertStringNotContainsString( 'onerror', $content, 'Event handlers must not be stored.' );
		$this->assertStringNotContainsString( 'style=', $content, 'Inline styles must not be stored.' );
		$this->assertStringNotContainsString( 'position:fixed', $content, 'CSS positioning must not survive.' );
		$this->assertStringNotContainsString( 'remote.example/track', $content, 'A CSS background URL must not be stored.' );
		$this->assertStringContainsString( 'Reply', $content, 'Legitimate content should survive.' );
	}

	/**
	 * Test that script markup in an archived post is stripped before storage.
	 *
	 * Covers scripts and inline styles. The import runs as a user with `unfiltered_html`,
	 * so kses filters are not installed for the request and wp_insert_post() stores the
	 * archive's content as-is. These posts are published publicly, so nothing else filters
	 * them before display.
	 *
	 * The style assertions are on the excerpt. `post_content` is rebuilt from the bare
	 * `<p>` matches by {@see \Activitypub\Blocks::filter_import_mastodon_post_data()}, so
	 * a styled element there is dropped for an unrelated reason and would pass whether or
	 * not the sanitizer does anything.
	 */
	public function test_import_posts_sanitizes_post_content() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'summary'   => '<span style="background-image:url(https://remote.example/track)">Heads up</span><script>alert(1)</script>',
							'content'   => '<p>Post<script>alert(1)</script><iframe srcdoc="x"></iframe><img src=x onerror="alert(1)"></p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$this->set_up_import( json_decode( $outbox_json, true ) );

		ob_start();
		Mastodon::import_posts();
		ob_get_clean();

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'Should import 1 post' );

		$this->assertStringNotContainsString( '<script', $posts[0]->post_content, 'Script tags must not be stored.' );
		$this->assertStringNotContainsString( '<iframe', $posts[0]->post_content, 'Iframes must not be stored.' );
		$this->assertStringNotContainsString( 'onerror', $posts[0]->post_content, 'Event handlers must not be stored.' );
		$this->assertStringContainsString( 'Post', $posts[0]->post_content, 'Legitimate content should survive.' );

		$this->assertStringNotContainsString( '<script', $posts[0]->post_excerpt, 'Script tags must not be stored in the excerpt.' );
		$this->assertStringNotContainsString( 'style=', $posts[0]->post_excerpt, 'Inline styles must not be stored in the excerpt.' );
		$this->assertStringNotContainsString( 'remote.example/track', $posts[0]->post_excerpt, 'A CSS background URL must not be stored.' );
		$this->assertStringContainsString( 'Heads up', $posts[0]->post_excerpt, 'Legitimate excerpt text should survive.' );
	}

	/**
	 * Test that re-importing an archive does not duplicate posts whose content changed.
	 *
	 * De-duplication used to key on an exact `post_content` match, so any change to what
	 * the importer stores (a new sanitizer, say) made previously imported posts stop
	 * matching and come back as duplicates. `_source_id` is the archive's own identifier
	 * and does not move.
	 */
	public function test_import_posts_does_not_duplicate_when_stored_content_differs() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Post</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		// Model an older import: same source id, content stored the way a previous version did.
		$existing_id = self::factory()->post->create(
			array(
				'post_author'  => $this->user_id,
				'post_content' => '<p style="color:red">Post</p>',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);
		\update_post_meta( $existing_id, '_source_id', 'https://mastodon.social/users/example/statuses/1' );

		$this->set_up_import( $outbox );

		ob_start();
		Mastodon::import_posts();
		ob_get_clean();

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'A post already imported under this source id must not be imported again.' );
		$this->assertSame( $existing_id, $posts[0]->ID, 'The existing post should be the one that is kept.' );
	}

	/**
	 * Test that replies to an already-imported post are still threaded onto it.
	 *
	 * Pass 3 maps self-replies onto their parent through the id pass 2 returns. A post
	 * matched by `_source_id` is reported as skipped, but it is still the parent, so
	 * dropping it from the mapping would silently discard every reply to it.
	 */
	public function test_import_posts_threads_replies_onto_an_already_imported_post() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Root post</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:35:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/2',
							'type'      => 'Note',
							'content'   => '<p>Thread continuation</p>',
							'published' => '2024-01-15T10:35:00Z',
							'inReplyTo' => 'https://mastodon.social/users/example/statuses/1',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		// An older import of the root post, with content a previous version stored.
		$existing_id = self::factory()->post->create(
			array(
				'post_author'  => $this->user_id,
				'post_content' => '<p style="color:red">Root post</p>',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);
		\update_post_meta( $existing_id, '_source_id', 'https://mastodon.social/users/example/statuses/1' );

		$this->set_up_import( json_decode( $outbox_json, true ) );

		ob_start();
		Mastodon::import_posts();
		ob_get_clean();

		$comments = get_comments( array( 'post_id' => $existing_id ) );

		$this->assertCount( 1, $comments, 'The reply should be threaded onto the post that was already imported.' );
		$this->assertStringContainsString( 'Thread continuation', $comments[0]->comment_content );
	}

	/**
	 * Test that a trashed import is still matched, rather than re-created.
	 *
	 * `post_exists()` takes no status argument here, so before the source-id lookup existed
	 * it matched a trashed post on content and skipped it. `post_status => 'any'` excludes
	 * statuses flagged `exclude_from_search`, and trash is one, so the lookup that replaced
	 * it was narrower on exactly that axis.
	 */
	public function test_import_posts_matches_a_trashed_import() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Post</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		// An older import, trashed by the user, whose stored content a newer sanitizer changed.
		$existing_id = self::factory()->post->create(
			array(
				'post_author'  => $this->user_id,
				'post_content' => '<p style="color:red">Post</p>',
				'post_status'  => 'trash',
				'post_type'    => 'post',
			)
		);
		\update_post_meta( $existing_id, '_source_id', 'https://mastodon.social/users/example/statuses/1' );

		$this->set_up_import( json_decode( $outbox_json, true ) );

		ob_start();
		Mastodon::import_posts();
		ob_get_clean();

		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 0, $posts, 'A trashed import must not come back as a fresh published copy.' );
	}

	/**
	 * Set up the importer static state for an outbox fixture.
	 *
	 * @param array $outbox The decoded outbox.
	 */
	private function set_up_import( $outbox ) {
		/*
		 * Model the real import: it runs in wp-admin as the importing user, who is an
		 * administrator. `kses_init()` installs no kses filters for a user with
		 * `unfiltered_html`, which is the condition the sanitization under test exists
		 * for. Without this the suite runs as user 0, kses is active, and the tests
		 * would pass whether or not the importer sanitizes anything.
		 */
		\wp_set_current_user( $this->user_id );
		\kses_init();

		$reflection = new ReflectionClass( Mastodon::class );

		foreach ( array(
			'outbox'            => $outbox,
			'author'            => $this->user_id,
			'fetch_attachments' => false,
		) as $name => $value ) {
			$property = $reflection->getProperty( $name );
			if ( \PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, $value );
		}
	}

	/**
	 * Test that external replies are imported as posts (not comments).
	 */
	public function test_import_external_replies_as_posts() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					// Reply to external post.
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Reply to someone else</p>',
							'published' => '2024-01-15T10:30:00Z',
							'inReplyTo' => 'https://other.server/users/someone/statuses/999',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'Imported 1 post', $output );

		// Should import as a post, not a comment.
		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'External reply should be imported as a post' );
		$this->assertStringContainsString( 'Reply to someone else', $posts[0]->post_content );

		// Should not create any comments.
		$comments = get_comments( array( 'post_id' => $posts[0]->ID ) );
		$this->assertCount( 0, $comments, 'Should not create comments for external replies' );
	}

	/**
	 * Test nested self-reply threading (A → B → C).
	 */
	public function test_import_nested_self_replies() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					// Root post (A).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:00:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Post A - Root</p>',
							'published' => '2024-01-15T10:00:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
					// Self-reply to A (B).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:05:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/2',
							'type'      => 'Note',
							'content'   => '<p>Post B - Reply to A</p>',
							'published' => '2024-01-15T10:05:00Z',
							'inReplyTo' => 'https://mastodon.social/users/example/statuses/1',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
					// Self-reply to B (C).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/3/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:10:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/3',
							'type'      => 'Note',
							'content'   => '<p>Post C - Reply to B</p>',
							'published' => '2024-01-15T10:10:00Z',
							'inReplyTo' => 'https://mastodon.social/users/example/statuses/2',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );

		// Should have 1 post.
		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'Should import 1 root post' );

		// Should have 2 comments (B and C).
		$comments = get_comments(
			array(
				'post_id' => $posts[0]->ID,
				'orderby' => 'comment_date',
				'order'   => 'ASC',
			)
		);

		$this->assertCount( 2, $comments, 'Should import 2 self-replies as comments' );

		// Comment B should be a top-level comment.
		$this->assertEquals( 0, $comments[0]->comment_parent, 'First comment should be top-level' );
		$this->assertStringContainsString( 'Post B', $comments[0]->comment_content );

		// Comment C should be a reply to B.
		$this->assertEquals( $comments[0]->comment_ID, $comments[1]->comment_parent, 'Second comment should be reply to first' );
		$this->assertStringContainsString( 'Post C', $comments[1]->comment_content );

		// Verify output.
		$this->assertStringContainsString( 'Imported 2 comments', $output );
	}

	/**
	 * Test that orphaned self-replies are skipped.
	 */
	public function test_import_orphaned_self_replies_are_skipped() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					// Self-reply without a parent in the import (orphaned).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:35:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/2',
							'type'      => 'Note',
							'content'   => '<p>Reply to missing parent</p>',
							'published' => '2024-01-15T10:35:00Z',
							'inReplyTo' => 'https://mastodon.social/users/example/statuses/1',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		$output = ob_get_clean();

		$this->assertTrue( $result );

		// Should not import any posts (the self-reply's parent is missing).
		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 0, $posts, 'Should not import any posts' );

		// Should report the skipped orphan.
		$this->assertStringContainsString( 'Skipped comments', $output );
		$this->assertStringContainsString( 'statuses/2', $output );
	}

	/**
	 * Test self-reply to an external reply (becomes comment on that post).
	 */
	public function test_self_reply_to_external_reply() {
		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					// External reply (imported as post).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:00:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Reply to external post</p>',
							'published' => '2024-01-15T10:00:00Z',
							'inReplyTo' => 'https://other.server/users/someone/statuses/999',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
					// Self-reply to the external reply (becomes comment).
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/2/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:05:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/2',
							'type'      => 'Note',
							'content'   => '<p>Adding more context</p>',
							'published' => '2024-01-15T10:05:00Z',
							'inReplyTo' => 'https://mastodon.social/users/example/statuses/1',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		ob_get_clean();

		$this->assertTrue( $result );

		// External reply should be imported as post.
		$posts = get_posts(
			array(
				'author'      => $this->user_id,
				'post_status' => 'publish',
				'numberposts' => 10,
			)
		);

		$this->assertCount( 1, $posts, 'External reply should be imported as post' );

		// Self-reply to external reply should be a comment on that post.
		$comments = get_comments( array( 'post_id' => $posts[0]->ID ) );
		$this->assertCount( 1, $comments, 'Self-reply should become comment on external reply post' );
		$this->assertStringContainsString( 'Adding more context', $comments[0]->comment_content );
	}

	/**
	 * Test that the filter hook is called.
	 */
	public function test_import_posts_calls_filter_hook() {
		$filter_called = false;

		$filter_callback = function ( $data, $post ) use ( &$filter_called ) {
			$filter_called = true;
			$this->assertIsArray( $data, 'Filter should receive array as first parameter' );
			$this->assertIsArray( $post, 'Filter should receive array as second parameter' );
			$this->assertArrayHasKey( 'post_content', $data, 'Data should have post_content key' );
			$this->assertArrayHasKey( 'type', $post, 'Post should have type key' );
			return $data;
		};

		add_filter( 'activitypub_import_mastodon_post_data', $filter_callback, 10, 2 );

		$outbox_json = wp_json_encode(
			array(
				'orderedItems' => array(
					array(
						'id'        => 'https://mastodon.social/users/example/statuses/1/activity',
						'type'      => 'Create',
						'actor'     => 'https://mastodon.social/users/example',
						'published' => '2024-01-15T10:30:00Z',
						'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
						'object'    => array(
							'id'        => 'https://mastodon.social/users/example/statuses/1',
							'type'      => 'Note',
							'content'   => '<p>Test post</p>',
							'published' => '2024-01-15T10:30:00Z',
							'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'tag'       => array(),
						),
					),
				),
			)
		);

		$outbox = json_decode( $outbox_json, true );

		$reflection = new ReflectionClass( Mastodon::class );

		$outbox_property = $reflection->getProperty( 'outbox' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$outbox_property->setAccessible( true );
		}
		$outbox_property->setValue( null, $outbox );

		$author_property = $reflection->getProperty( 'author' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$author_property->setAccessible( true );
		}
		$author_property->setValue( null, $this->user_id );

		$fetch_attachments_property = $reflection->getProperty( 'fetch_attachments' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$fetch_attachments_property->setAccessible( true );
		}
		$fetch_attachments_property->setValue( null, false );

		ob_start();
		$result = Mastodon::import_posts();
		ob_get_clean(); // Suppress output.

		$this->assertTrue( $result );
		$this->assertTrue( $filter_called, 'activitypub_import_mastodon_post_data filter should be called' );

		remove_filter( 'activitypub_import_mastodon_post_data', $filter_callback );
	}

	/**
	 * Test maybe_unwrap_archive() unwraps nested folder structure.
	 */
	public function test_maybe_unwrap_archive_with_nested_folder() {
		\WP_Filesystem();
		global $wp_filesystem;

		// Create temp directory structure: archive/nested-folder/outbox.json.
		$temp_dir   = \get_temp_dir() . 'activitypub-test-' . \uniqid();
		$nested_dir = $temp_dir . '/nested-folder';

		\wp_mkdir_p( $nested_dir );
		$wp_filesystem->put_contents( $nested_dir . '/outbox.json', '{}' );

		// Set self::$archive via Reflection.
		$reflection = new ReflectionClass( Mastodon::class );

		$archive_property = $reflection->getProperty( 'archive' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$archive_property->setAccessible( true );
		}
		$archive_property->setValue( null, $temp_dir );

		// Call private method via Reflection.
		$method = $reflection->getMethod( 'maybe_unwrap_archive' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$method->invoke( null );

		// Assert archive path was updated to nested folder.
		$this->assertSame( $nested_dir, $archive_property->getValue() );

		// Cleanup.
		$wp_filesystem->delete( $temp_dir, true );
	}

	/**
	 * Data provider for archives, with and without an outbox, and a file that is no archive.
	 *
	 * @return array[]
	 */
	public function archive_provider() {
		return array(
			'without outbox' => array( array( 'notes.txt' => 'notes' ) ),
			'with outbox'    => array( array( 'outbox.json' => '{"orderedItems":[]}' ) ),
			'not an archive' => array( null ),
		);
	}

	/**
	 * Test that import() unpacks the archive outside wp-content and removes it afterwards.
	 *
	 * @dataProvider archive_provider
	 * @covers \Activitypub\WP_Admin\Import\Mastodon::import
	 *
	 * @param array|null $entries File names and contents of the archive, or null for a file that is no archive.
	 */
	public function test_import_removes_its_working_directory( $entries ) {
		if ( ! \class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'ZipArchive is not available.' );
		}

		$zip_file = \wp_tempnam( 'archive.zip' );
		if ( null === $entries ) {
			\file_put_contents( $zip_file, 'not an archive' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		} else {
			$zip = new \ZipArchive();
			$zip->open( $zip_file, \ZipArchive::OVERWRITE );
			foreach ( $entries as $name => $content ) {
				$zip->addFromString( $name, $content );
			}
			$zip->close();
		}

		$import_id = self::factory()->attachment->create( array( 'post_mime_type' => 'application/zip' ) );
		\update_attached_file( $import_id, $zip_file );

		$reflection = new ReflectionClass( Mastodon::class );
		$property   = $reflection->getProperty( 'import_id' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( null, $import_id );

		$working_dirs = \glob( \trailingslashit( \get_temp_dir() ) . 'activitypub-import-*' );
		$import_files = \glob( WP_CONTENT_DIR . '/import/*' );

		// What the import works with, seen while it runs.
		$during   = array();
		$on_start = static function () use ( $reflection, &$during ): void {
			$archive = $reflection->getProperty( 'archive' );
			if ( \PHP_VERSION_ID < 80100 ) {
				$archive->setAccessible( true );
			}
			$during = array(
				'archive'   => $archive->getValue(),
				'real_path' => \realpath( $archive->getValue() ),
				'mode'      => \fileperms( $archive->getValue() ) & 0777,
				'allowed'   => \apply_filters( 'activitypub_allowed_import_directories', array( WP_CONTENT_DIR ), '' ),
			);
		};
		\add_action( 'import_start', $on_start );

		\ob_start();
		Mastodon::import();
		$output = \ob_get_clean();

		\remove_action( 'import_start', $on_start );

		if ( null === $entries ) {
			$this->assertStringNotContainsString( 'All done', $output, 'A file that is no archive is not imported.' );
		}

		if ( isset( $entries['outbox.json'] ) ) {
			$this->assertStringStartsWith( \trailingslashit( \get_temp_dir() ) . 'activitypub-import-', $during['archive'], 'The archive is unpacked into the temp directory.' );
			$this->assertNotFalse( $during['real_path'], 'The working directory exists during the import.' );
			$this->assertSame( 0700, $during['mode'], 'Only the owner can read the working directory.' );
			$this->assertSame( array( $during['real_path'] ), $during['allowed'], 'Only the archive is allowed for local media.' );
			$this->assertDirectoryDoesNotExist( $during['archive'], 'The working directory is removed.' );
			$this->assertSame( array( WP_CONTENT_DIR ), \apply_filters( 'activitypub_allowed_import_directories', array( WP_CONTENT_DIR ), '' ), 'The restriction ends with the import.' );
		}

		$this->assertSame( $working_dirs, \glob( \trailingslashit( \get_temp_dir() ) . 'activitypub-import-*' ), 'No working directory is left behind.' );
		$this->assertSame( $import_files, \glob( WP_CONTENT_DIR . '/import/*' ), 'Nothing is unpacked into wp-content.' );

		\wp_delete_file( $zip_file );
	}

	/**
	 * Import an archive with a photo post without text, a reply to it, and an older text post.
	 *
	 * @param bool  $fetch_attachments Whether to import the attachments.
	 * @param array $files             Media files to add to the archive.
	 *
	 * @return string The output of the import.
	 */
	private function import_archive_with_photo_post( $fetch_attachments, $files ) {
		if ( ! \class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'ZipArchive is not available.' );
		}

		$public = array( 'https://www.w3.org/ns/activitystreams#Public' );
		$actor  = 'https://mastodon.social/users/example';
		$notes  = array(
			array(
				'id'         => $actor . '/statuses/2',
				'content'    => '',
				'published'  => '2024-01-15T10:30:00Z',
				'attachment' => array(
					array(
						'type'      => 'Document',
						'mediaType' => 'image/jpeg',
						'url'       => '/media_attachments/photo.jpg',
						'name'      => 'A photo',
					),
				),
			),
			array(
				'id'        => $actor . '/statuses/3',
				'inReplyTo' => $actor . '/statuses/2',
				'content'   => '<p>Reply to the photo</p>',
				'published' => '2024-01-15T10:35:00Z',
			),
			array(
				'id'        => $actor . '/statuses/4',
				'content'   => '<p>Text after the photo</p>',
				'published' => '2024-01-16T10:30:00Z',
			),
		);

		$items = array();
		foreach ( $notes as $note ) {
			$items[] = array(
				'id'        => $note['id'] . '/activity',
				'type'      => 'Create',
				'actor'     => $actor,
				'published' => $note['published'],
				'to'        => $public,
				'object'    => $note + array(
					'type' => 'Note',
					'to'   => $public,
				),
			);
		}

		$zip_file = \wp_tempnam( 'archive.zip' );
		$zip      = new \ZipArchive();
		$zip->open( $zip_file, \ZipArchive::OVERWRITE );
		$zip->addFromString( 'outbox.json', \wp_json_encode( array( 'orderedItems' => $items ) ) );
		foreach ( $files as $name => $path ) {
			$zip->addFile( $path, $name );
		}
		$zip->close();

		$import_id = self::factory()->attachment->create( array( 'post_mime_type' => 'application/zip' ) );
		\update_attached_file( $import_id, $zip_file );

		$properties = array(
			'import_id'         => $import_id,
			'author'            => $this->user_id,
			'fetch_attachments' => $fetch_attachments,
		);
		foreach ( $properties as $name => $value ) {
			$property = new \ReflectionProperty( Mastodon::class, $name );
			if ( \PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, $value );
		}

		\ob_start();
		Mastodon::import();
		$output = \ob_get_clean();

		\wp_delete_file( $zip_file );

		return $output;
	}

	/**
	 * Get the posts of the import user, oldest first.
	 *
	 * @return \WP_Post[] The posts.
	 */
	private function get_imported_posts() {
		return \get_posts(
			array(
				'author'      => $this->user_id,
				'numberposts' => 10,
				'order'       => 'ASC',
			)
		);
	}

	/**
	 * Test that a photo post without text is imported with its photo, and does not stop the import.
	 *
	 * @covers \Activitypub\WP_Admin\Import\Mastodon::import_posts
	 */
	public function test_import_photo_post_without_text() {
		$files  = array( 'media_attachments/photo.jpg' => DIR_TESTDATA . '/images/canola.jpg' );
		$output = $this->import_archive_with_photo_post( true, $files );

		$this->assertStringContainsString( 'Imported 2 posts', $output );
		$this->assertStringContainsString( 'Imported 1 comment', $output );
		$this->assertStringNotContainsString( 'Skipped', $output );

		$posts = $this->get_imported_posts();
		$this->assertCount( 2, $posts );
		$this->assertStringContainsString( '<!-- wp:image', $posts[0]->post_content );
		$this->assertCount( 1, \get_attached_media( 'image', $posts[0]->ID ) );
		$this->assertCount( 1, \get_comments( array( 'post_id' => $posts[0]->ID ) ) );
		$this->assertStringContainsString( 'Text after the photo', $posts[1]->post_content );

		// A second import recognizes the photo post.
		$output = $this->import_archive_with_photo_post( true, $files );
		$this->assertStringContainsString( 'Imported 0 posts', $output );
		$this->assertCount( 2, $this->get_imported_posts() );
	}

	/**
	 * Data provider for imports in which the photo is not available.
	 *
	 * @return array[]
	 */
	public function missing_photo_provider() {
		return array(
			'attachments are not imported' => array( false ),
			'photo is not in the archive'  => array( true ),
		);
	}

	/**
	 * Test that a post without text and without a photo is skipped, and does not stop the import.
	 *
	 * @dataProvider missing_photo_provider
	 * @covers \Activitypub\WP_Admin\Import\Mastodon::import_posts
	 *
	 * @param bool $fetch_attachments Whether to import the attachments.
	 */
	public function test_import_skips_post_without_text_and_photo( $fetch_attachments ) {
		$output = $this->import_archive_with_photo_post( $fetch_attachments, array() );

		$this->assertStringContainsString( 'Imported 1 post.', $output );
		$this->assertStringContainsString( 'https://mastodon.social/users/example/statuses/2', $output, 'The photo post is reported as skipped.' );

		$posts = $this->get_imported_posts();
		$this->assertCount( 1, $posts );
		$this->assertStringContainsString( 'Text after the photo', $posts[0]->post_content );
	}

	/**
	 * Import public notes without an archive, one per hour.
	 *
	 * @param array[] $notes The notes, with the status number as `id` and `inReplyTo`.
	 *
	 * @return string The output of the import.
	 */
	private function import_notes( $notes ) {
		$public = array( 'https://www.w3.org/ns/activitystreams#Public' );
		$actor  = 'https://mastodon.social/users/example';
		$items  = array();

		foreach ( $notes as $hour => $note ) {
			$note['id'] = $actor . '/statuses/' . $note['id'];
			if ( isset( $note['inReplyTo'] ) ) {
				$note['inReplyTo'] = $actor . '/statuses/' . $note['inReplyTo'];
			}

			$published = \sprintf( '2024-01-15T%02d:00:00Z', $hour );
			$items[]   = array(
				'type'      => 'Create',
				'actor'     => $actor,
				'published' => $published,
				'to'        => $public,
				'object'    => $note + array(
					'type'      => 'Note',
					'published' => $published,
					'to'        => $public,
				),
			);
		}

		$properties = array(
			'outbox'            => array( 'orderedItems' => $items ),
			'author'            => $this->user_id,
			'fetch_attachments' => true,
		);
		foreach ( $properties as $name => $value ) {
			$property = new \ReflectionProperty( Mastodon::class, $name );
			if ( \PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, $value );
		}

		\ob_start();
		Mastodon::import_posts();

		return \ob_get_clean();
	}

	/**
	 * Test that a post without text is not taken for another post with the same date.
	 *
	 * @covers \Activitypub\WP_Admin\Import\Mastodon::import_posts
	 */
	public function test_import_post_without_text_does_not_match_by_date() {
		$other_id = self::factory()->post->create( array( 'post_date' => \get_date_from_gmt( '2024-01-15 00:00:00' ) ) );

		$this->import_notes(
			array(
				array(
					'id'         => 1,
					'content'    => '',
					'attachment' => array( array( 'url' => '/media_attachments/missing.jpg' ) ),
				),
				array(
					'id'        => 2,
					'inReplyTo' => 1,
					'content'   => '<p>Reply to the photo</p>',
				),
			)
		);

		$this->assertCount( 0, \get_comments( array( 'post_id' => $other_id ) ) );
	}

	/**
	 * Test that a self-reply without text is skipped, and that the replies to it are kept.
	 *
	 * @covers \Activitypub\WP_Admin\Import\Mastodon::import_posts
	 */
	public function test_import_skips_self_reply_without_text() {
		$notes = array(
			array(
				'id'      => 1,
				'content' => '<p>Root</p>',
			),
			array(
				'id'        => 2,
				'inReplyTo' => 1,
				'content'   => '',
			),
			array(
				'id'        => 3,
				'inReplyTo' => 2,
				'content'   => '<p>First</p>',
			),
			array(
				'id'        => 4,
				'inReplyTo' => 3,
				'content'   => '',
			),
			array(
				'id'        => 5,
				'inReplyTo' => 4,
				'content'   => '<p>Second</p>',
			),
		);

		$output = $this->import_notes( $notes );

		$this->assertStringContainsString( 'Imported 2 comments', $output );
		$this->assertStringContainsString( 'statuses/2<br>', $output );
		$this->assertStringContainsString( 'statuses/4', $output );

		$comments = \get_comments(
			array(
				'user_id' => $this->user_id,
				'orderby' => 'comment_date_gmt',
				'order'   => 'ASC',
			)
		);

		$this->assertCount( 2, $comments );
		$this->assertStringContainsString( 'First', $comments[0]->comment_content );
		$this->assertSame( '0', $comments[0]->comment_parent );
		$this->assertStringContainsString( 'Second', $comments[1]->comment_content );
		$this->assertSame( $comments[0]->comment_ID, $comments[1]->comment_parent );
	}
}
